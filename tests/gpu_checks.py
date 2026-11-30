"""Videos, pictures, voices, songs and 3D models on a GPU worker (Gpu, gpu.php, colab/atelier_worker.py), end to end against an isolated test instance, never
production. The worker runs here with its test pattern, tone and shape engines (ffmpeg, Pillow) instead of ComfyUI, so no GPU is needed.

    python3 tests/gpu_checks.py http://127.0.0.1:8099 <data dir> <setup token>

Runs on a fresh instance (it makes the first account) or after tests/http_checks.py (it signs in with TEST_PASSWORD).
"""
import base64, hashlib, http.cookiejar, io, json, os, sqlite3, struct, sys, tempfile, threading, time, urllib.error, urllib.request, zlib

base, data_dir, setup_token = sys.argv[1:]
sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'colab'))
import atelier_worker as w  # noqa: E402


class Session:
    def __init__(self):
        self.client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.client.addheaders = [('Accept-Language', 'pt-BR')]
        self.csrf = ''

    def request(self, action, data=None):
        headers = {} if data is None else {'Content-Type': 'application/json', 'X-CSRF-Token': self.csrf}
        req = urllib.request.Request(base + '/index.php?action=' + action, data=None if data is None else json.dumps(data).encode(), headers=headers)
        try:
            response = self.client.open(req)
            raw = response.read()
            result = json.loads(raw) if 'application/json' in response.headers.get('Content-Type', '') else raw
            if isinstance(result, dict) and result.get('csrf'):
                self.csrf = result['csrf']
            return response.status, result
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read())


def check(ok, message):
    assert ok, message
    print('PASS', message)


def gpu(action, body=None, token=None, method='POST', raw=None, query=''):
    headers = {'Content-Type': 'application/json'}
    if token is not None:
        headers['Authorization'] = 'Bearer ' + token
    data = raw if raw is not None else (None if method == 'GET' else json.dumps(body or {}).encode())
    req = urllib.request.Request(f'{base}/gpu.php?action={action}{query}', data=data, method=method, headers=headers)
    try:
        response = urllib.request.urlopen(req)
        text = response.read()
        return response.status, (json.loads(text) if 'json' in response.headers.get('Content-Type', '') else text)
    except urllib.error.HTTPError as e:
        text = e.read()
        try:
            return e.code, json.loads(text)
        except ValueError:
            return e.code, text


def png(width, height, rgb=(200, 80, 40)):
    def chunk(kind, data):
        return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data) & 0xffffffff)
    rows = b''.join(b'\x00' + bytes(rgb) * width for _ in range(height))
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(rows)) + chunk(b'IEND', b'')


def data_url(width, height):
    return 'data:image/png;base64,' + base64.b64encode(png(width, height)).decode()


def new_id():
    return os.urandom(16).hex()


def until(condition, seconds=30, message='condition'):
    end = time.time() + seconds
    while time.time() < end:
        value = condition()
        if value:
            return value
        time.sleep(0.3)
    raise AssertionError('timed out waiting for ' + message)


def job(session, id):
    return next((j for j in session.request('jobs&scope=history')[1]['jobs'] if j['id'] == id), None)


class Run:
    """A worker in a thread, as the notebook runs it."""

    def __init__(self, token, engine=None, max_jobs=None, idle=None):
        self.state = w.State()
        self.api = w.Atelier(base, token, self.state)
        if idle is not None:
            self.api.idle_minutes = lambda: idle
        self.worker = w.Worker(self.api, [engine or w.Fake(steps=3, pause=0.2)], comfy=None, downloads=None,
                               workdir=tempfile.mkdtemp(prefix='atelier-gpu-'), shutdown=False, max_jobs=max_jobs, preload=False)
        self.why = None
        self.thread = threading.Thread(target=self._go, daemon=True)
        self.thread.start()

    def _go(self):
        try:
            self.why = self.worker.run()
        except w.Revoked:
            self.why = 'revoked'
        self.state.set(phase='off')
        try:
            self.api.call('bye', {'reason': self.why}, attempts=1)
        except Exception:
            pass

    def wait(self, seconds=60):
        self.thread.join(seconds)
        assert not self.thread.is_alive(), 'the worker did not stop'
        return self.why


owner = Session()
request = owner.request
state = request('state')[1]
if not state['initialized']:
    password = 'test-password-long-enough'
    check(request('setup', {'name': 'dono', 'password': password, 'token': setup_token})[0] == 200, 'a fresh instance gets its first account')
else:
    password = os.environ.get('TEST_PASSWORD', 'new-test-password-long-enough')
    check(request('login', {'name': 'dono', 'password': password})[0] == 200, 'the owner signs in')

# The token: made in Settings, shown once, kept only as a sealed key.
code, status = request('gpu')
check(code == 200 and status['token'] is None and status['worker'] is None and status['engines']['h3']['audio'] is True, 'without a token there is no worker')
check(request('gpu-token', {})[0] == 200, 'a worker token is made')
code, made = request('gpu-token', {})
token = made['token']
check(code == 200 and token.startswith('igv_') and made['url'].startswith('http') and made['token'] is not None, 'a new token replaces the earlier one and comes with the address')
raw = b''.join(bytes(r[0]) for r in sqlite3.connect(data_dir + '/vault.sqlite').execute('SELECT token_key FROM gpu_workers'))
check(token.split('_')[2].encode() not in raw, 'the token\'s secret is not kept on the server')
check(gpu('hello', {})[0] == 401, 'the worker endpoint needs a token')
check(gpu('hello', {}, token='igv_' + 'a' * 24 + '_' + 'b' * 43)[0] == 401, 'an unknown token is refused')
check(gpu('hello', {}, token=token, method='GET')[0] == 405, 'the worker endpoint answers only POST')
code, hello = gpu('hello', {'state': {'phase': 'setup', 'gpu': 'Test GPU', 'started': int(time.time()), 'engines': ['h3', 'nope']}}, token=token)
check(code == 200 and hello['account'] == 'dono' and 'h3' in hello['engines'] and hello['piece'] >= 1048576 and hello['stop'] is False, 'hello names the account, the models and the piece size')
worker_state = request('gpu')[1]['worker']
check(worker_state and worker_state['gpu'] == 'Test GPU' and worker_state['phase'] == 'setup' and worker_state['engines'] == ['h3'], 'the page sees the worker that is on, with only the models it knows')
code, source = gpu('worker', {}, token=token)
check(code == 200 and b'class Worker' in source and b'def run(' in source, 'the notebook loads the worker from the server')
check(gpu('nothing', {}, token=token)[0] == 404, 'an unknown action is not found')

# Requests are checked against the model before they wait for the GPU.
check(request('video-create', {'id': new_id(), 'prompt': ''})[0] == 422, 'a video needs a prompt')
check(request('video-create', {'id': new_id(), 'prompt': 'x', 'options': {'seconds': 30}})[0] == 422, 'the length stays within the model\'s range')
check(request('video-create', {'id': new_id(), 'prompt': 'x', 'options': {'seconds': 5}, 'inputs': [{'kind': 'image', 'role': 'key', 'at': 7, 'data': data_url(64, 64)}]})[0] == 422, 'a picture is pinned inside the video')
check(request('video-create', {'id': new_id(), 'prompt': 'x', 'options': {'mode': 'video', 'op': 'continue'}, 'inputs': [{'kind': 'image', 'role': 'ref', 'data': data_url(64, 64)}]})[0] == 422, 'a video from a video needs the video')
check(request('video-create', {'id': new_id(), 'prompt': 'x', 'options': {'engine': 'nope'}})[0] == 422, 'an unknown model is refused')

# A video from a first frame: queued, taken by the worker, made, uploaded and kept in the library with its prompt.
first = new_id()
code, created = request('video-create', {'id': first, 'prompt': 'A paper boat sails across a puddle', 'label': 'Barco',
                                         'options': {'mode': 'new', 'seconds': 5, 'aspect': '16:9', 'quality': 'fast', 'resolution': '480p', 'seed': 77},
                                         'inputs': [{'kind': 'image', 'role': 'key', 'at': 0, 'data': data_url(96, 64)}]})
check(code == 201 and created['job']['status'] == 'queued' and created['job']['kind'] == 'video' and created['job']['runner'] == 'gpu', 'a video request waits for the GPU')
check(request('video-create', {'id': first, 'prompt': 'again'})[1]['job']['id'] == first, 'sending the same request again does not make a second one')
check(request('run', {'id': first})[1]['job']['status'] == 'queued', 'the page\'s image runner leaves video requests alone')
check(request('gpu')[1]['queued'] == 1, 'the queue counts the waiting video')
run = Run(token, max_jobs=1)
check(run.wait() == 'done', 'the worker takes the request and finishes it')
done = job(owner, first)
check(done['status'] == 'completed' and len(done['image_ids']) == 1 and done.get('progress') is None, 'the request is completed with its video')
row = next((r for r in request('library')[1]['items'] if r[0] == done['image_ids'][0]), None)
check(row is not None and row[4] & 2, 'the video is in the library')
item = request('detail&id=' + row[0])[1]['image']
check(item['kind'] == 'video' and item['title'] == 'Barco' and item['parent_ids'] == [] and item.get('job_id') == first, 'with the request\'s label')
check(item['prompt'] == 'A paper boat sails across a puddle' and item.get('generated') is True and item.get('audio') is True and item.get('seed') == 77,
      'the video keeps its prompt, its seed and that it has sound')
check(item['width'] > 0 and item['height'] > 0 and abs(item['duration'] - 124 / 24) < 0.2, 'its size and duration come from the file')

# A bigger video goes up in several pieces and comes back byte for byte.
class Big(w.Fake):
    def make(self, worker, job, report, cancelled):
        path = os.path.join(worker.workdir, 'big.mp4')
        w.sh(['ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=640x360:rate=24', '-f', 'lavfi', '-i', 'sine=frequency=330',
              '-t', '6', '-vf', 'noise=alls=90:allf=t+u', '-c:v', 'libx264', '-b:v', '30M', '-minrate', '30M', '-maxrate', '30M', '-bufsize', '4M',
              '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest', path], timeout=180)
        self.digest = hashlib.sha256(open(path, 'rb').read()).hexdigest()
        self.size = os.path.getsize(path)
        return path, {'seed': 5}

big = Big()
second = new_id()
request('video-create', {'id': second, 'prompt': 'Rain on a window', 'options': {'seconds': 6}})
run = Run(token, engine=big, max_jobs=1)
check(run.wait(120) == 'done', 'the worker sends a bigger video')
done = job(owner, second)
check(big.size > 2 * hello['piece'] and done['status'] == 'completed', 'a video of several pieces arrives whole')
response = owner.client.open(base + '/index.php?action=video&download=1&id=' + done['image_ids'][0])
check(hashlib.sha256(response.read()).hexdigest() == big.digest, 'the library gives back exactly the video the GPU made')

# Continuing that video: the worker downloads it in pieces, byte for byte, and the continuation comes joined to it.
class Keeps(w.Fake):
    def make(self, worker, job, report, cancelled):
        fetch = w.Inputs.fetch
        def keep(worker_, job_, folder, report_):
            inputs = fetch(worker_, job_, folder, report_)
            self.digests = [hashlib.sha256(open(v['path'], 'rb').read()).hexdigest() for v in inputs.videos]
            return inputs
        w.Inputs.fetch = keep
        try:
            return super().make(worker, job, report, cancelled)
        finally:
            w.Inputs.fetch = fetch

keeps = Keeps(steps=2, pause=0.1)
source = done['image_ids'][0]
following = new_id()
code, created = request('video-create', {'id': following, 'prompt': 'The rain stops and the sun comes out', 'options': {'mode': 'video', 'op': 'continue', 'seconds': 5},
                                         'inputs': [{'kind': 'video', 'role': 'source', 'id': source}]})
check(code == 201 and created['job']['inputs'][0]['id'] == source and created['job']['parent_ids'] == [source], 'a video can be continued')
run = Run(token, engine=keeps, max_jobs=1)
check(run.wait(180) == 'done', 'the worker continues the video')
check(keeps.digests == [big.digest], 'the worker downloads exactly the video it continues')
continued = job(owner, following)
item = request('detail&id=' + continued['image_ids'][0])[1]['image']
check(continued['status'] == 'completed' and abs(item['duration'] - (6 - 22 / 24 + 124 / 24)) < 0.3 and item['parent_ids'] == [source],
      'the continuation comes joined to the video, without repeating its last frames')

# Failing and cancelling.
failing = new_id()
request('video-create', {'id': failing, 'prompt': 'please fail'})
run = Run(token, max_jobs=1)
run.wait()
failed = job(owner, failing)
check(failed['status'] == 'failed' and 'The test asked this request to fail' in failed['error'], 'a video the GPU cannot make fails with its reason')
cancelled = new_id()
request('video-create', {'id': cancelled, 'prompt': 'A slow sunrise'})
run = Run(token, engine=w.Fake(steps=30, pause=0.3), max_jobs=1)
until(lambda: (job(owner, cancelled) or {}).get('status') == 'running', 30, 'the request to start')
check(request('cancel', {'id': cancelled})[1]['job']['status'] == 'cancelling', 'a running video can be cancelled')
run.wait()
check(job(owner, cancelled)['status'] == 'cancelled', 'the worker stops the video and Atelier marks it cancelled')
queued = new_id()
request('video-create', {'id': queued, 'prompt': 'Never made'})
check(request('cancel', {'id': queued})[1]['job']['status'] == 'cancelled', 'a waiting video is cancelled at once')

# Progress the page shows, and a worker that disappears in the middle of a video.
lost = new_id()
request('video-create', {'id': lost, 'prompt': 'Lost in the middle'})
code, claimed = gpu('claim', {'engines': ['h3'], 'wait': 0}, token=token)
check(code == 200 and claimed['job']['id'] == lost and claimed['job']['prompt'] == 'Lost in the middle' and claimed['job']['options']['engine'] == 'h3', 'the worker gets the prompt and the options')
code, answer = gpu('progress', {'job': lost, 'phase': 'generating', 'done': 2, 'total': 6, 'eta': 40, 'message': 'step'}, token=token)
check(code == 200 and answer['cancel'] is False, 'the worker reports its progress')
running = job(owner, lost)
check(running['phase'] == 'generating' and running['progress']['done'] == 2 and running['progress']['total'] == 6, 'the page sees the steps done')
db = sqlite3.connect(data_dir + '/vault.sqlite')
db.execute('UPDATE jobs SET updated=updated-400 WHERE id=?', (lost,))
db.commit()
uncertain = job(owner, lost)
check(uncertain['status'] == 'uncertain' and 'GPU' in uncertain['error'], 'a video whose GPU went silent is marked as interrupted')
check(gpu('progress', {'job': new_id(), 'phase': 'generating'}, token=token)[0] == 404, 'progress for an unknown request is refused')
code, ended = gpu('fail', {'job': lost, 'error': 'gone'}, token=token)
check(code == 200 and ended['job']['status'] == 'failed', 'the worker can still close it')
check(gpu('progress', {'job': lost, 'phase': 'generating'}, token=token)[0] == 409, 'a request that ended tells the worker to drop it')

# Pictures with MiniMax H3-Image: the same requests as the image APIs, made by the worker (its Pillow test pattern here).
from PIL import Image, ImageDraw  # noqa: E402


def picture_url(image, kind='PNG'):
    buffer = io.BytesIO()
    image.save(buffer, kind)
    return f'data:image/{kind.lower()};base64,' + base64.b64encode(buffer.getvalue()).decode()


def picture_of(image_id):
    return Image.open(io.BytesIO(owner.client.open(base + '/index.php?action=image&id=' + image_id).read()))


check(request('gpu-lora', {'url': 'https://huggingface.co/someone/loras/blob/main/README.md'})[0] == 422, 'a LoRA link must be a .safetensors file')
code, saved = request('gpu-lora', {'url': 'https://huggingface.co/someone/loras/blob/main/watercolor_v2.safetensors', 'trigger': 'wtrclr style', 'strength': 0.8})
entry = (saved.get('loras') or [{}])[-1]
check(code == 200 and entry['name'] == 'watercolor v2' and entry['url'].endswith('/resolve/main/watercolor_v2.safetensors'), 'a LoRA from Hugging Face joins the list, named after its file')
lora = entry['id']
check([l['id'] for l in request('gpu-loras')[1]['loras']] == [lora], 'the list of LoRAs comes back')
check(request('state')[1]['models'].get('minimax-h3-image', {}).get('provider') == 'gpu', 'the generator offers MiniMax H3-Image')
painted = new_id()
code, created = request('create', {'id': painted, 'prompt': 'A lighthouse at dusk, @1 style', 'references': [{'data': picture_url(Image.new('RGB', (300, 200), (20, 90, 160)))}],
                                   'options': {'model': 'minimax-h3-image', 'quality': 'low', 'size': '1536x1024', 'format': 'jpeg', 'compression': 80,
                                               'thinking': 'medium', 'seed': 4242, 'loras': [{'id': lora, 'strength': 0.6}]}})
check(code == 201 and created['job']['runner'] == 'gpu' and created['job']['kind'] == 'image' and created['job']['status'] == 'queued', 'a picture request waits for the GPU')
check(gpu('hello', {}, token=token)[1]['queued'] == ['h3-image'], 'a worker that starts knows which models the waiting requests need')
fake = w.FakeImage(steps=2, pause=0.1)
run = Run(token, engine=fake, max_jobs=1)
check(run.wait() == 'done', 'the worker takes the picture request and finishes it')
done = job(owner, painted)
check(done['status'] == 'completed' and len(done['image_ids']) == 1, 'the request is completed with its picture')
item = request('detail&id=' + done['image_ids'][0])[1]['image']
check(item['mime'] == 'image/jpeg' and abs(item['width'] / item['height'] - 1.5) < 0.05, 'the picture comes in the format and the shape asked for')
check(item['options']['seed'] == 4242 and item['options']['loras'][0]['strength'] == 0.6 and item['options']['loras'][0]['name'] == 'watercolor v2', 'it keeps its seed and the LoRAs it was made with')
check(item['planned_prompt'].startswith('Expanded (edit): Reference Media: <Picture 1> aspect_ratio 3:2') and 'A lighthouse at dusk, <Picture 1> style' in item['planned_prompt']
      and 'User Aspect Ratio Selection: 3:2' in item['planned_prompt'], 'Plan gives the expander the request, the pictures\' shapes and the shape asked for')
check(fake.prompts[-1].startswith('wtrclr style\n\n') and 'Expanded (edit)' in fake.prompts[-1], 'the model gets the expanded prompt with the LoRA\'s trigger words')

# Expanding a picture of the library: the new areas come from the GPU and the original stays exactly as it was.
original = Image.new('RGB', (400, 300), (200, 40, 40))
code, imported = request('import', {'data': picture_url(original)})
parent = imported['image']['id']
frame = Image.new('RGBA', (600, 300), (0, 0, 0, 0))
frame.paste(original, (100, 0))
area = Image.new('RGBA', (600, 300), (0, 0, 0, 0))
ImageDraw.Draw(area).rectangle((100, 0, 499, 299), fill=(0, 0, 0, 255))
expanding = new_id()
code, created = request('create', {'id': expanding, 'prompt': 'Expand the image by filling only the transparent areas.', 'operation': 'expand', 'parent_id': parent,
                                   'references': [{'data': picture_url(frame), 'source_id': parent}], 'mask': picture_url(area), 'label': 'Expansion',
                                   'options': {'model': 'minimax-h3-image', 'quality': 'medium', 'size': '600x300', 'format': 'png', 'thinking': 'off'}})
check(code == 201 and created['job']['runner'] == 'gpu', 'an expansion goes to the GPU')
run = Run(token, engine=w.FakeImage(steps=2, pause=0.1), max_jobs=1)
check(run.wait() == 'done', 'the worker expands the picture')
done = job(owner, expanding)
item = request('detail&id=' + done['image_ids'][0])[1]['image']
result = picture_of(done['image_ids'][0]).convert('RGB')
check(item['parent_ids'] == [parent] and result.size == (600, 300) and item.get('planned_prompt') in (None, ''), 'the expansion is a new version at the frame\'s size')
check(result.getpixel((300, 150)) == (200, 40, 40) and result.getpixel((20, 150)) != (200, 40, 40) and result.getpixel((20, 150)) != (128, 128, 128),
      'the original stays as it was and the new areas are drawn')

# A picture the GPU cannot make fails with its reason; the expander failing only skips Plan.
failing = new_id()
request('create', {'id': failing, 'prompt': 'please fail', 'options': {'model': 'minimax-h3-image', 'quality': 'low', 'size': '1024x1024'}})
run = Run(token, engine=w.FakeImage(steps=1, pause=0.05), max_jobs=1)
run.wait()
check(job(owner, failing)['status'] == 'failed' and 'The test asked this request to fail' in job(owner, failing)['error'], 'a picture the GPU cannot make fails with its reason')
skipped = new_id()
request('create', {'id': skipped, 'prompt': 'plan-fail: a quiet harbor', 'options': {'model': 'minimax-h3-image', 'quality': 'low', 'size': '1024x1024', 'thinking': 'medium'}})
run = Run(token, engine=w.FakeImage(steps=1, pause=0.05), max_jobs=1)
run.wait()
done = job(owner, skipped)
item = request('detail&id=' + done['image_ids'][0])[1]['image']
check(done['status'] == 'completed' and not item.get('planned_prompt') and item.get('planning_skipped') == 'failed', 'when the expander fails the picture is made from the prompt as written')
# Settings › GPU › Save the pictures as JPEG: a picture that would be a PNG comes as a JPEG at the quality chosen, saved by
# the worker before it sends it.
check(request('gpu')[1]['pictures'] == {'jpeg': False, 'quality': 85, 'range': [50, 100]}, 'the page reads how the GPU saves the pictures')
check(request('gpu-pictures', {'jpeg': True, 'quality': 30})[0] == 422, 'a JPEG quality under 50 is refused')
code, status = request('gpu-pictures', {'jpeg': True, 'quality': 85})
check(code == 200 and status['pictures']['jpeg'] is True and status['pictures']['quality'] == 85, 'JPEG at 85 can be turned on')
compact = new_id()
request('create', {'id': compact, 'prompt': 'A wide harbor at noon', 'options': {'model': 'minimax-h3-image', 'quality': 'low', 'size': '2400x1600', 'format': 'png', 'thinking': 'off'}})
run = Run(token, engine=w.FakeImage(steps=1, pause=0.05), max_jobs=1)
check(run.wait() == 'done', 'the worker makes it')
done = job(owner, compact)
item = request('detail&id=' + done['image_ids'][0])[1]['image']
saved = owner.client.open(base + '/index.php?action=image&id=' + done['image_ids'][0]).read()
check(item['mime'] == 'image/jpeg' and saved[:3] == b'\xff\xd8\xff' and item['options']['format'] == 'jpeg' and item['options']['compression'] == 85,
      'a request for a PNG comes as a JPEG at 85, and its details say so')
check(request('gpu-pictures', {'jpeg': False})[1]['pictures'] == {'jpeg': False, 'quality': 85, 'range': [50, 100]}, 'turned off again, keeping the quality')
check(gpu('hello', {}, token=token)[1]['recent'] == 'h3-image', 'a worker that starts with nothing waiting loads the model used last')
check(request('gpu-lora-delete', {'id': lora})[0] == 200 and not request('gpu-loras')[1]['loras'], 'a LoRA leaves the list')
for made in (painted, expanding, skipped, compact):
    for made_id in job(owner, made)['image_ids']:
        request('trash', {'id': made_id})
        request('purge', {'id': made_id})
request('trash', {'id': parent})
request('purge', {'id': parent})

# Voices and songs (the Audio tab) on the worker: its test tones stand in for the models; the sound editor is the real one
# (ffmpeg). A track from the device to clone, a voice made from it, a song, an edit as a new version, and the GPU's size.
def wav(seconds, frequency=440):
    out = os.path.join(tempfile.mkdtemp(prefix='atelier-sound-'), 'voice.wav')
    w.ffmpeg(['-f', 'lavfi', '-i', f'sine=frequency={frequency}:sample_rate=44100:duration={seconds}', '-ac', '1', '-c:a', 'pcm_s16le', out])
    with open(out, 'rb') as f:
        return f.read()


def upload_track(data, **fields):
    code, started = request('video-start', {'size': len(data)})
    check(code == 201, 'a sound upload starts')
    req = urllib.request.Request(f'{base}/index.php?action=video-chunk&id={started["id"]}&offset=0', data=data,
                                 headers={'X-CSRF-Token': owner.csrf, 'Content-Type': 'application/octet-stream'})
    owner.client.open(req).read()
    code, made = request('audio-finish', {'id': started['id'], **fields})
    check(code == 201 and made['track']['id'], 'the sound becomes a track')
    return made['track']


def track(id):
    return request('audio-detail&id=' + id)[1]['track']


def cover(id):
    return request(f'image&id={id}')[1]


voice_bytes = wav(6)
voice = upload_track(voice_bytes, name='Minha voz', duration=6.0, sample_rate=44100, channels=1, mode='voice', transcript='Uma frase que eu disse.')
spoken = new_id()
code, created = request('audio-create', {'id': spoken, 'mode': 'voice', 'engine': 'qwen3-tts', 'voice': 'clone', 'voice_id': voice['id'], 'consent': True,
                                         'text': 'Bom dia. Hoje vamos falar de barcos de papel.', 'language': 'pt', 'format': 'mp3', 'seed': 4242})
check(code == 201 and created['job']['kind'] == 'audio' and created['job']['runner'] == 'gpu' and created['job']['status'] == 'queued', 'a cloned voice waits for the GPU')
code, small = gpu('claim', {'engines': ['higgs-v3', 'fish-drama3'], 'wait': 0, 'vram': 15360}, token=token)
check(code == 200 and small['job'] is None, 'a worker without those models takes nothing')
fake_voice = w.FakeSound('qwen3-tts', steps=2, pause=0.1)
run = Run(token, engine=fake_voice, max_jobs=1)
check(run.wait() == 'done', 'the worker makes the voice')
made = job(owner, spoken)
check(made['status'] == 'completed' and len(made['image_ids']) == 1, 'the request is completed with its track')
check(fake_voice.digests == [hashlib.sha256(voice_bytes).hexdigest()], 'the worker downloads the voice to clone byte for byte')
prepared = fake_voice.options['prepared']
check(fake_voice.options['engine'] == 'qwen3-tts' and prepared['text'] == 'Bom dia. Hoje vamos falar de barcos de papel.' and prepared['language_name'] == 'Portuguese'
      and prepared['instruct'] == '', 'it gets the text in the form of its model (a clone takes no instruction)')
said = track(made['image_ids'][0])
check(said['mime'] == 'audio/mpeg' and said['mode'] == 'voice' and said.get('voice_of') == voice['id'] and said.get('seed') == 4242,
      'the voice is an MP3 in the Audio tab, with the voice it cloned and its seed')
check(0.5 < said['duration'] < 4.5 and said.get('sample_rate') == 48000, 'its length and sample rate come from the file')
wave = cover(said['id'])
check(isinstance(wave, bytes) and wave[:3] == b'\xff\xd8\xff', 'it gets a picture of its wave as the cover')

song = new_id()
lyrics = '[Verse]\nUm barco de papel\nNa chuva da manhã\n\n[Chorus]\nVai, vai, barquinho'
code, created = request('audio-create', {'id': song, 'mode': 'music', 'engine': 'ace-step-15', 'format': 'flac', 'seconds': 30, 'language': 'pt',
                                         'song': {'title': 'Barquinho', 'style': 'bossa nova, violão, voz suave', 'lyrics': lyrics, 'bpm': 96}})
check(code == 201 and created['job']['status'] == 'queued', 'a song waits for the GPU')
fake_song = w.FakeSound('ace-step-15', steps=2, pause=0.1)
run = Run(token, engine=fake_song, max_jobs=1)
run.wait()
made = job(owner, song)
check(made['status'] == 'completed', 'the worker makes the song')
prepared = fake_song.options['prepared']
check(prepared['lyrics'].startswith('[Verse]\nUm barco') and 'bossa nova' in prepared['tags'] and prepared['bpm'] == 96 and prepared['language'] == 'pt'
      and fake_song.digests == [], 'it gets the lyrics and the style in ACE-Step\'s form')
sung = track(made['image_ids'][0])
check(sung['mime'] == 'audio/flac' and sung['title'] == 'Barquinho' and sung['mode'] == 'music', 'the song is a FLAC with its title')

# The sound editor on the worker (MCP edit_audio): the cut, fades and volume become a version of the track with its cover.
code, issued = request('mcp-token', {})
mcp_token = issued['token']


def tool(name, arguments):
    body = {'jsonrpc': '2.0', 'id': 1, 'method': 'tools/call', 'params': {'name': name, 'arguments': arguments}}
    req = urllib.request.Request(issued['url'], data=json.dumps(body).encode(),
                                 headers={'Content-Type': 'application/json', 'Accept': 'application/json', 'Authorization': 'Bearer ' + mcp_token})
    answer = json.loads(urllib.request.urlopen(req).read())
    return json.loads(answer['result']['content'][0]['text']) if not answer['result'].get('isError') else answer['result']


edited = tool('edit_audio', {'track_id': sung['id'], 'cut': 'keep', 'start': 0.5, 'end': 2.5, 'fade_out': 0.5, 'normalize': True})
edit_id = edited['request']['request_id']
check(edited['request']['status'] == 'queued' and edited['request']['kind'] == 'audio', 'an edit through MCP waits for the worker')
run = Run(token, engine=w.SoundEdit(), max_jobs=1)
run.wait()
made = job(owner, edit_id)
check(made['status'] == 'completed', 'the worker cuts the song with ffmpeg')
cut = track(made['image_ids'][0])
check(sung['id'] in (cut.get('parent_ids') or []) and cut['operation'] == 'edit' and abs(cut['duration'] - 2.0) < 0.05 and cut['mime'] == 'audio/flac',
      'the edit is a version of the song, two seconds long, in its format')
check(cut['title'] == 'Barquinho' and cover(cut['id']) == cover(sung['id']), 'with the song\'s title and cover')

failing = new_id()
request('audio-create', {'id': failing, 'mode': 'voice', 'engine': 'qwen3-tts', 'voice': 'preset', 'text': 'please fail now'})
run = Run(token, engine=w.FakeSound('qwen3-tts', steps=1, pause=0.05), max_jobs=1)
run.wait()
check(job(owner, failing)['status'] == 'failed' and 'The test asked this request to fail' in job(owner, failing)['error'], 'a voice the GPU cannot make fails with its reason')
wrong = new_id()
request('audio-create', {'id': wrong, 'mode': 'voice', 'engine': 'qwen3-tts', 'voice': 'preset', 'text': 'A video model does not speak.'})
code, claimed = gpu('claim', {'engines': ['qwen3-tts'], 'wait': 0}, token=token)
check(claimed['job']['kind'] == 'audio' and claimed['job']['options']['prepared']['text'] == 'A video model does not speak.', 'the worker gets the request in its model\'s form')
gpu('fail', {'job': wrong, 'error': 'checked'}, token=token)

# A voice whose model needs more GPU memory than the worker has waits for a larger GPU; a T4 runs the voices that fit it.
big = new_id()
request('audio-create', {'id': big, 'mode': 'voice', 'engine': 'higgs-v3', 'voice': 'preset', 'text': 'Only on a larger GPU.'})
check(gpu('claim', {'engines': ['higgs-v3'], 'wait': 0, 'vram': 15360}, token=token)[1]['job'] is None, 'a T4 does not take a voice that needs an L4')
code, claimed = gpu('claim', {'engines': ['higgs-v3'], 'wait': 0, 'vram': 23034}, token=token)
check(claimed['job']['id'] == big, 'an L4 takes it')
gpu('fail', {'job': big, 'error': 'checked'}, token=token)
check(w.gpu_problem('Tesla T4', 15360, [w.Qwen3Tts(), w.H3()]) == '', 'a T4 will do for the voices')
problem = w.gpu_problem('Tesla T4', 15360, [w.Higgs3(), w.MiniMaxMusic3()])
check('needs an L4' in problem and 'Tesla T4' in problem, 'a T4 is too small when every model needs an L4, and says which GPU')
check('A100' in w.gpu_problem('Tesla T4', 15360, [w.H3(), w.H3Image()]), 'the video and picture models still ask for an A100 or a G4')
check(w.gpu_problem('', 0, [w.SoundEdit(), w.FakeSound('qwen3-tts')]) == '', 'the editor and the test tones need no GPU')
real_gpu_info = w.gpu_info
w.gpu_info = lambda: ('Tesla T4', 15360, (12, 4))
small_voice, big_voice = w.FakeSound('qwen3-tts'), w.FakeSound('higgs-v3')
small_voice.min_mb, big_voice.min_mb = 14000, 20000
try:
    state = w.State()
    api = w.Atelier(base, token, state)
    worker = w.Worker(api, [small_voice, big_voice, w.SoundEdit()], comfy=None, downloads=None, workdir=tempfile.mkdtemp(prefix='atelier-gpu-'),
                      shutdown=False, max_jobs=None, preload=False)
    api.idle_minutes = lambda: 0.01
    worker.run()
finally:
    w.gpu_info = real_gpu_info
check(sorted(worker.engines) == ['edit', 'qwen3-tts'] and worker.vram == 15360, 'a worker on a T4 leaves out the models it cannot hold')
api.call('bye', {'reason': 'checked'}, attempts=1)
for made_id in (said['id'], sung['id'], cut['id'], voice['id']):
    request('trash', {'id': made_id})
    request('purge', {'id': made_id})
for ended in request('jobs&scope=history')[1]['jobs']:
    if ended.get('kind') == 'audio':
        request('dismiss', {'id': ended['id']})
check(request('audio-list')[1]['tracks'] == [], 'the tracks made here leave the Audio tab')

# 3D models on the worker: its test shapes (a GLB cube, an SPZ ball of gaussians) stand in for Pixal3D and Idol. The
# picture and the extra views arrive byte for byte, the model joins the library with its cover, and the viewer's actions.
def raw(action, **params):
    query = '&'.join(f'{k}={v}' for k, v in params.items())
    response = owner.client.open(f'{base}/index.php?action={action}&{query}')
    return response.status, response.headers, response.read()


figure = Image.new('RGB', (320, 400), (235, 235, 235))
ImageDraw.Draw(figure).ellipse((80, 80, 240, 360), fill=(180, 60, 40))
side = Image.new('RGB', (320, 400), (230, 230, 230))
ImageDraw.Draw(side).rectangle((120, 80, 200, 360), fill=(180, 60, 40))
front_id = request('import', {'data': picture_url(figure)})[1]['image']['id']
left_id = request('import', {'data': picture_url(side)})[1]['image']['id']
mesh_job = new_id()
code, created = request('model3d-create', {'id': mesh_job, 'image_id': front_id, 'engine': 'pixal3d', 'quality': 'high', 'views': {'left': left_id}, 'seed': 21})
check(code == 201 and created['job']['kind'] == '3d' and created['job']['runner'] == 'gpu' and created['job']['roles'] == ['front', 'left'], 'a 3D model waits for the GPU with its views')
check(request('model3d-create', {'id': new_id(), 'image_id': front_id, 'engine': 'idol', 'views': {'back': left_id}})[0] == 422, 'extra views are only for Pixal3D')
check(gpu('claim', {'engines': ['pixal3d'], 'wait': 0, 'vram': 15360}, token=token)[1]['job'] is None, 'a T4 leaves a mesh for an A100')
fake_mesh = w.Fake3d('pixal3d', steps=2, pause=0.1)
run = Run(token, engine=fake_mesh, max_jobs=1)
check(run.wait() == 'done', 'the worker makes the 3D model')
made = job(owner, mesh_job)
check(made['status'] == 'completed' and len(made['image_ids']) == 1, 'the request is completed with its model')
check(fake_mesh.roles == ['front', 'left'] and len(fake_mesh.digests) == 2, 'the worker gets the picture and the view, in their roles')
model_id = made['image_ids'][0]
detail = request(f'model3d-detail&id={model_id}')[1]
model = detail['model']
check(model['kind'] == '3d' and model['format'] == 'glb' and model['faces'] == 12 and model['vertices'] == 24 and model['engine'] == 'pixal3d', 'it is a GLB in the library, with its faces and vertices')
check(model['source_image'] == front_id and model['views'] == [{'role': 'left', 'id': left_id}] and model['poster'] == 'source' and model['seed'] == 21, 'with the pictures it was made from, its seed and a cover to draw')
status, headers, body = raw('model3d', id=model_id)
check(status == 200 and body[:4] == b'glTF' and headers['Content-Type'] == 'model/gltf-binary' and int(headers['Content-Length']) == model['size'], 'the viewer reads the GLB')
status, headers, body = raw('model3d', id=model_id, download=1)
check(f'atelier-{model_id}.glb' in headers.get('Content-Disposition', ''), 'and it downloads as a .glb file')
check(cover(model_id)[:3] == b'\xff\xd8\xff', 'its cover is a JPEG')
rows = request('library&origin=3d')[1]['items']
check([r[0] for r in rows] == [model_id] and rows[0][4] & 64, 'the 3D filter of the library shows it')
check(request('model3d-tilt', {'id': model_id, 'tilt': 270})[1]['model']['tilt'] == 270 and request('model3d-tilt', {'id': model_id, 'tilt': 30})[0] == 422, 'the viewer stands it up a quarter turn')
shot = Image.new('RGBA', (640, 480), (0, 0, 0, 0))
ImageDraw.Draw(shot).ellipse((200, 100, 440, 380), fill=(180, 60, 40, 255))
code, saved = request('import', {'data': picture_url(shot), 'model': model_id})
check(code == 201 and saved['image']['source']['model_id'] == model_id and saved['image']['operation'] == 'view', 'a saved view is a picture that links to the model')
check([v['id'] for v in request(f'model3d-detail&id={model_id}')[1]['views']] == [saved['image']['id']], 'and the model lists it')
code, covered = request('model3d-cover', {'id': model_id, 'data': picture_url(shot.convert('RGB'), 'JPEG')})
check(code == 200 and covered['model']['poster'] == 'view' and covered['model']['width'] == 640, 'a view becomes the cover')
check(request('model3d-create', {'id': new_id(), 'image_id': model_id})[0] == 422, 'a 3D model is not a picture to start from')

splat_job = new_id()
request('model3d-create', {'id': splat_job, 'image_id': saved['image']['id'], 'engine': 'idol', 'quality': 'high'})
fake_splat = w.Fake3d('idol', steps=1, pause=0.05)
run = Run(token, engine=fake_splat, max_jobs=1)
run.wait()
splat = request(f'model3d-detail&id={job(owner, splat_job)["image_ids"][0]}')[1]['model']
check(splat['format'] == 'spz' and splat['gaussians'] == 4096 and splat['poster'] == 'render', 'a splat comes back as an SPZ with its gaussians and a render as its cover')
check(raw('model3d', id=splat['id'])[2][:2] == b'\x1f\x8b', 'the viewer reads the SPZ')
failing = new_id()
request('model3d-create', {'id': failing, 'image_id': front_id, 'engine': 'triposplat', 'seed': 666})
run = Run(token, engine=w.Fake3d('triposplat', steps=1, pause=0.05), max_jobs=1)
run.wait()
check(job(owner, failing)['status'] == 'failed' and 'could not make the 3D model' in job(owner, failing)['error'], 'a 3D model the GPU cannot make fails with its reason')
check(w.gpu_problem('Tesla T4', 15360, [w.Idol(), w.Pixal3D()]) == '' and 'A100' in w.gpu_problem('Tesla T4', 15360, [w.Pixal3D(), w.Trellis2()]), 'a T4 will do for the splats, not for the meshes')
check(w.glb_counts('/nonexistent') == {} and w.spz_count('/nonexistent') == {}, 'counting a missing file gives nothing')
for made_id in (model_id, splat['id'], saved['image']['id'], front_id, left_id):
    request('trash', {'id': made_id})
    request('purge', {'id': made_id})
for ended in request('jobs&scope=history')[1]['jobs']:
    if ended.get('kind') == '3d':
        request('dismiss', {'id': ended['id']})
check(request('library&origin=3d')[1]['items'] == [], 'the 3D models made here leave the library')

# One GPU for two accounts: a new account made with "Use my GPU too" sends its GPU requests to the owner's notebook,
# which makes them with the owner's token and sends them to that account's library. The owner sees neither; saying no
# stops it at once.
code, made_user = request('user-create', {'name': 'convidado', 'password': 'guest-password-long-enough', 'copy_api_key': False, 'share_gpu': True})
check(code == 201, 'an account is made with Use my GPU too')
guest = Session()
guest.request('state')
check(guest.request('login', {'name': 'convidado', 'password': 'guest-password-long-enough'})[0] == 200, 'the new account signs in')
seen = guest.request('gpu')[1]
check(seen['token'] is None and [(s['name'], s['state']) for s in seen['shared']] == [('dono', 'on')], 'it uses the owner\'s GPU from the start, without a token of its own')
check(('convidado', True, 'on') in [(o['name'], o['on'], o['state']) for o in request('gpu')[1]['shares']], 'the owner sees that it uses this GPU')
shared_video = new_id()
check(guest.request('video-create', {'id': shared_video, 'prompt': 'A kite over the dunes', 'label': 'Pipa', 'options': {'seconds': 5}})[0] == 201, 'the account asks for a video')
code, hello_shared = gpu('hello', {}, token=token)
check(code == 200 and hello_shared['account'] == 'dono' and hello_shared['shared'] == ['convidado'] and 'h3' in hello_shared['queued'],
      'the worker learns that it also works for that account, and what waits there')
run = Run(token, max_jobs=1)
check(run.wait() == 'done', 'the owner\'s worker makes the account\'s video')
done = job(guest, shared_video)
check(done['status'] == 'completed' and len(done['image_ids']) == 1, 'the account\'s request is completed')
item = guest.request('detail&id=' + done['image_ids'][0])[1]['image']
check(item['kind'] == 'video' and item['title'] == 'Pipa' and item['prompt'] == 'A kite over the dunes', 'the video is in the account\'s own library, with its prompt')
check(job(owner, shared_video) is None and request('detail&id=' + done['image_ids'][0])[0] == 404, 'the owner sees neither the request nor the video')
run = Run(token)
until(lambda: (guest.request('gpu')[1]['worker'] or {}).get('host') == 'dono', 30, 'the account to see the owner\'s notebook as its GPU')
idle_before = request('gpu')[1]['idle_minutes']
seen_by_guest = guest.request('gpu-idle', {'minutes': 45})[1]
check(seen_by_guest['host'] == 'dono' and seen_by_guest['idle_minutes'] == 45 and request('gpu')[1]['idle_minutes'] == 45,
      'the account chooses when the shared GPU turns off by itself, for its owner too')
request('gpu-idle', {'minutes': idle_before})
check(guest.request('gpu-share-answer', {'host': seen['shared'][0]['host'], 'use': False})[1]['worker'] is None, 'saying no, the account no longer sees that GPU')
check([o['state'] for o in request('gpu')[1]['shares'] if o['name'] == 'convidado'] == ['off'], 'and the owner sees the no')
waiting = new_id()
guest.request('video-create', {'id': waiting, 'prompt': 'Never made here', 'options': {'seconds': 5}})
time.sleep(4)
check(job(guest, waiting)['status'] == 'queued', 'the notebook that is on takes no more of its requests')
request('gpu-stop', {})
check(run.wait() == 'asked', 'the owner turns the notebook off')
guest.request('cancel', {'id': waiting})
check(guest.request('gpu-share-answer', {'host': seen['shared'][0]['host'], 'use': True})[1]['shared'][0]['state'] == 'on', 'yes again works again')
# One person, several accounts, one Colab: the account turns the shared notebook off from its own settings.
run = Run(token)
until(lambda: (guest.request('gpu')[1]['worker'] or {}).get('host') == 'dono', 30, 'the account to see the owner\'s notebook again')
check(guest.request('gpu-stop', {})[1]['worker']['stopping'] is True, 'the account asks the shared GPU to turn off')
check(run.wait() == 'asked', 'and the owner\'s notebook turns off')
check(request('gpu-share', {'user': made_user['user']['id'], 'on': False})[0] == 200 and guest.request('gpu')[1]['shared'] == [], 'the owner can stop sharing')
check(request('user-delete', {'id': made_user['user']['id'], 'password': password})[0] == 200, 'the account is deleted')
# Deleting it asked for the owner's password, which counts against the owner's 8 confirmations per 15 minutes; the
# browser checks that follow use all of theirs, so this one is given back.
owner_id = db.execute("SELECT id FROM users WHERE name='dono'").fetchone()[0]
db.execute('UPDATE attempts SET count=count-1 WHERE bucket=? AND count>0', (hashlib.sha256(('confirm-password:' + owner_id).encode()).hexdigest(),))
db.commit()

# Turning off: from the page, when idle, and when the token is revoked.
run = Run(token)
until(lambda: (request('gpu')[1]['worker'] or {}).get('phase') == 'ready', 30, 'the worker to be ready')
status = request('gpu')[1]
check(status['worker']['off_at'] is not None and status['worker']['stopping'] is False, 'the page knows when the GPU turns itself off')
check(request('gpu-stop', {})[1]['worker']['stopping'] is True, 'Turn off now reaches the worker')
check(run.wait() == 'asked', 'the worker turns off when asked')
check(request('gpu')[1]['worker'] is None, 'and the page sees it off')
run = Run(token)
until(lambda: (request('gpu')[1]['worker'] or {}).get('phase') == 'ready', 30, 'a new session')
check(request('gpu')[1]['worker']['stopping'] is False, 'an earlier Turn off now does not stop the next session')
request('gpu-stop', {})
run.wait()
run = Run(token, idle=0.05)
check(run.wait(30) == 'idle', 'the worker turns off by itself without requests')

# A GPU too small for the models (Colab gave an L4 instead of the A100): it says so and turns off before installing anything.
check(w.gpu_problem('NVIDIA A100-SXM4-80GB', 81920) == '' and w.gpu_problem('NVIDIA A100-SXM4-40GB', 40960) == '', 'an A100 will do')
problem = w.gpu_problem('NVIDIA L4', 23034)
check('NVIDIA L4 with 22 GB' in problem and 'A100' in problem and 'Change runtime type' in problem and 'no GPU' in w.gpu_problem('', 0), 'an L4, or no GPU, is named with what to choose instead')
real_gpu_info = w.gpu_info
w.gpu_info = lambda: ('NVIDIA L4', 23034, (12, 4))
comfy_dir = os.path.join(tempfile.mkdtemp(prefix='atelier-comfy-'), 'ComfyUI')
try:
    small = w.run(base, token, comfy_dir=comfy_dir, engine='h3-image', shutdown=False)
finally:
    w.gpu_info = real_gpu_info
check(small == 'gpu' and not os.path.exists(os.path.join(comfy_dir, 'main.py')), 'the worker stops on that GPU, before installing ComfyUI')
last = request('gpu')[1]
check(last['worker'] is None and (last['last'] or {}).get('why') == 'gpu' and last['last']['gpu'] == 'NVIDIA L4' and last['last']['vram'] == 23034, 'the page learns why, with the GPU it got')
run = Run(token)
until(lambda: (request('gpu')[1]['worker'] or {}).get('phase') == 'ready', 30, 'the worker to be ready')
check(request('gpu')[1]['last'] is None, 'a new session clears it')
request('gpu-stop', {})
run.wait()
check(request('gpu-idle', {'minutes': 7})[0] == 422 and request('gpu-idle', {'minutes': 30})[1]['idle_minutes'] == 30, 'the idle minutes come from a short list')
run = Run(token)
until(lambda: (request('gpu')[1]['worker'] or {}).get('phase') == 'ready', 30, 'the worker to be ready')
check(request('gpu-revoke', {})[1]['token'] is None, 'the token can be revoked')
orphan = new_id()
request('video-create', {'id': orphan, 'prompt': 'Asked while the token is revoked'})
check(run.wait() == 'revoked', 'a revoked token stops the worker')
check(job(owner, orphan)['status'] == 'queued', 'a worker waiting for requests with a revoked token takes none')
request('cancel', {'id': orphan})
check(gpu('hello', {}, token=token)[0] == 401, 'and it opens nothing anymore')

# The library and the feed as they were, for the browser checks that run on this instance next.
for ended in request('jobs&scope=history')[1]['jobs']:
    if ended.get('kind') != 'video':
        continue
    for made_id in ended.get('image_ids') or []:
        request('trash', {'id': made_id})
        request('purge', {'id': made_id})
    request('dismiss', {'id': ended['id']})
check(not any(r[4] & 2 for r in request('library')[1]['items']), 'the videos made here leave the library')
print('All GPU checks passed.')
