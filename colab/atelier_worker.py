"""Atelier's GPU worker.

Runs in a notebook on a GPU (Google Colab), takes the video, picture, voice, music and 3D requests of one Atelier
account and sends what it makes back to its library. It only ever calls the Atelier server (gpu.php) with short requests: nothing
on the GPU is exposed to the internet, no tunnel or proxy is used, and the models run in ComfyUI (or, for the voices, in
servers of their own) on 127.0.0.1 inside the runtime.

    import atelier_worker
    atelier_worker.run('https://atelier.example.com', token)

The runtime stays on while requests come, so the models are downloaded and loaded once per session, and it turns itself
off (google.colab.runtime.unassign) after the account's idle minutes without a request, or when someone presses "Turn
off now" in Atelier, so the GPU's credits are not spent on waiting.

The notebook (atelier_gpu.ipynb) loads this file from the Atelier server, so it always matches the server's version.
"""
from __future__ import annotations

import base64
import hashlib
import io
import json
import math
import os
import random
import re
import shutil
import subprocess
import sys
import threading
import time
import traceback
import urllib.error
import urllib.parse
import urllib.request
import uuid

VERSION = '1.4'
USER_AGENT = 'AtelierGpuWorker/' + VERSION
# The ComfyUI release the workflows below were written and checked against (its MiniMax H3 nodes).
COMFY_REPO = 'https://github.com/comfyanonymous/ComfyUI'
COMFY_REF = 'v0.46.0'
# The longest a single video, picture or sound may take before the worker gives up on it.
JOB_TIMEOUT = 75 * 60
# The least GPU memory the video and picture models work with (MB): an A100 has 40 or 80 GB, a G4 (RTX PRO 6000
# Blackwell) 96 GB. An L4 (22 GB) or a T4 (15 GB) can't hold them; the voices and songs run on those (each engine's min_mb).
MIN_GPU_MB = 38000


def log(message: str) -> None:
    print(time.strftime('%H:%M:%S'), message, flush=True)


class Revoked(Exception):
    """The token was revoked or replaced in Atelier: nothing more can be done with it."""


class Gone(Exception):
    """The request is no longer running on Atelier (it was cancelled or ended there): drop it."""


class Cancelled(Exception):
    """The owner cancelled the request while it was being made."""


class WrongGpu(Exception):
    """The runtime's GPU is too small for every model it would run (Colab gave a smaller GPU than they need)."""


def gpu_problem(name: str, memory: int, engines: list | None = None) -> str:
    """What is wrong with the runtime's GPU, or '' when it will do: for the video and picture models (no engines given,
    or only those), or for the smallest of the engines given (the voices and songs fit a T4 or an L4)."""
    needs = None if engines is None else [e for e in engines if getattr(e, 'min_mb', 0) > 0]
    if needs == []:
        return ''
    least = MIN_GPU_MB if needs is None else min(e.min_mb for e in needs)
    if memory >= least:
        return ''
    what = f'an {name} with {round(memory / 1024)} GB of GPU memory' if name else 'no GPU'
    if needs is None or all(getattr(e, 'kind', 'video') in ('video', 'image') for e in needs):
        return (f'This runtime has {what}, and MiniMax H3 and H3-Image need an A100 or a G4 (RTX PRO 6000, 96 GB). In Colab '
                'choose Runtime › Change runtime type › A100 or G4, then Runtime › Run all. If Colab still gives another GPU, '
                'those are busy: try the other one, or again later.')
    gpu = next((g for mb, g in GPU_NAMES if mb >= least), GPU_NAMES[-1][1])
    return (f'This runtime has {what}, and the smallest of its models needs {"a" if gpu.startswith("T") else "an"} {gpu} or larger. In Colab choose Runtime › '
            f'Change runtime type › a GPU, then Runtime › Run all.')


class ServerError(Exception):
    def __init__(self, status: int, message: str):
        super().__init__(message)
        self.status = status


# ---------------------------------------------------------------------------------------------------------------------
# Atelier
# ---------------------------------------------------------------------------------------------------------------------

class State:
    """How the worker is, sent with every call so the page shows it: phase, GPU, a line about what it does."""

    def __init__(self):
        self.lock = threading.Lock()
        self.data = {'phase': 'setup', 'message': 'Starting', 'started': int(time.time()), 'version': VERSION}

    def set(self, **values) -> None:
        with self.lock:
            for name, value in values.items():
                if value is None:
                    self.data.pop(name, None)
                else:
                    self.data[name] = value

    def snapshot(self) -> dict:
        with self.lock:
            return dict(self.data)


class Atelier:
    """The account's endpoint for workers: gpu.php, authenticated by the worker token."""

    def __init__(self, url: str, token: str, state: State):
        url = url.strip().rstrip('/')
        if not re.match(r'^https?://', url):
            url = 'https://' + url
        url = re.sub(r'/(index|gpu|mcp)\.php$', '', url)
        self.endpoint = url + '/gpu.php'
        self.token = token.strip()
        self.state = state
        self.last_call = 0.0
        self.last_contact = time.time()
        self.lock = threading.Lock()
        self.directives = {'stop': False, 'idle_minutes': 15}

    def _post(self, query: dict, body: bytes, content_type: str, timeout: float):
        request = urllib.request.Request(self.endpoint + '?' + urllib.parse.urlencode(query), data=body, method='POST', headers={
            'Authorization': 'Bearer ' + self.token, 'Content-Type': content_type, 'Accept': 'application/json', 'User-Agent': USER_AGENT})
        try:
            with urllib.request.urlopen(request, timeout=timeout) as response:
                return response.status, response.read()
        except urllib.error.HTTPError as error:
            return error.code, error.read()

    def call(self, action: str, body: dict | None = None, *, attempts: int = 6, timeout: float = 60, raw: bytes | None = None,
             query: dict | None = None) -> dict:
        """One call, retried with a growing pause when the network or the server fails. 4xx answers are not retried."""
        if raw is None:
            payload = dict(body or {})
            payload['state'] = self.state.snapshot()
            data, content_type = json.dumps(payload).encode(), 'application/json'
        else:
            data, content_type = raw, 'application/octet-stream'
        error: Exception = RuntimeError('No attempt was made.')
        for attempt in range(attempts):
            self.last_call = time.time()
            try:
                status, answer = self._post({'action': action, **(query or {})}, data, content_type, timeout)
            except (urllib.error.URLError, TimeoutError, ConnectionError, OSError) as failure:
                error = failure
            else:
                try:
                    result = json.loads(answer)
                except ValueError:
                    result = None
                message = result.get('error') if isinstance(result, dict) and isinstance(result.get('error'), str) else f'HTTP {status}'
                if status == 401:
                    raise Revoked(message)
                if 200 <= status < 300 and isinstance(result, dict):
                    self.last_contact = time.time()
                    with self.lock:
                        for name in ('stop', 'idle_minutes'):
                            if name in result:
                                self.directives[name] = result[name]
                    return result
                if status == 409:
                    raise Gone(message)
                error = ServerError(status, message)
                if 400 <= status < 500 and status not in (408, 425, 429):
                    raise error
            if attempt < attempts - 1:
                time.sleep(min(30, 2 ** attempt) + random.random())
        raise error

    def fetch(self, action: str, query: dict, *, attempts: int = 6, timeout: float = 120) -> bytes:
        """Bytes from Atelier (a piece of a video a request starts from), retried as call() does."""
        error: Exception = RuntimeError('No attempt was made.')
        for attempt in range(attempts):
            self.last_call = time.time()
            try:
                status, answer = self._post({'action': action, **query}, b'{}', 'application/json', timeout)
            except (urllib.error.URLError, TimeoutError, ConnectionError, OSError) as failure:
                error = failure
            else:
                if 200 <= status < 300:
                    self.last_contact = time.time()
                    return answer
                try:
                    message = json.loads(answer).get('error') or f'HTTP {status}'
                except (ValueError, AttributeError):
                    message = f'HTTP {status}'
                if status == 401:
                    raise Revoked(message)
                if status == 409:
                    raise Gone(message)
                error = ServerError(status, message)
                if 400 <= status < 500 and status not in (408, 425, 429):
                    raise error
            if attempt < attempts - 1:
                time.sleep(min(30, 2 ** attempt) + random.random())
        raise error

    def stop_wanted(self) -> bool:
        with self.lock:
            return bool(self.directives.get('stop'))

    def idle_minutes(self) -> int:
        with self.lock:
            return int(self.directives.get('idle_minutes') or 15)


# ---------------------------------------------------------------------------------------------------------------------
# The runtime
# ---------------------------------------------------------------------------------------------------------------------

def sh(command: list[str], *, cwd: str | None = None, timeout: float | None = None, check: bool = True, env: dict | None = None) -> str:
    result = subprocess.run(command, cwd=cwd, timeout=timeout, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, env=env)
    if check and result.returncode != 0:
        raise RuntimeError(f'{" ".join(command[:3])} failed: {result.stdout.strip()[-800:]}')
    return result.stdout


def gpu_info() -> tuple[str, int, tuple[int, int] | None]:
    """The GPU's name, its memory in MB and the CUDA version its driver supports (nvidia-smi), or ('', 0, None)."""
    if not shutil.which('nvidia-smi'):
        return '', 0, None
    try:
        line = sh(['nvidia-smi', '--query-gpu=name,memory.total', '--format=csv,noheader,nounits'], timeout=30).strip().splitlines()[0]
        name, memory = [part.strip() for part in line.split(',')[:2]]
        header = sh(['nvidia-smi'], timeout=30, check=False)
        match = re.search(r'CUDA Version:\s*(\d+)\.(\d+)', header)
        return name, int(float(memory)), (int(match[1]), int(match[2])) if match else None
    except Exception:
        return '', 0, None


def runs_on(arch: str, archs: list[str]) -> bool:
    """Whether a PyTorch build with these architectures (torch.cuda.get_arch_list()) runs on a GPU of this one (sm_86…):
    its own kernels, or PTX of an older one that the driver compiles for it."""
    if not arch:
        return True
    number = lambda name: int(re.sub(r'\D', '', name) or 0)
    return arch in archs or any(a.startswith('compute_') and number(a) <= number(arch) for a in archs)


def in_colab() -> bool:
    return 'google.colab' in sys.modules or os.path.isdir('/content') and os.environ.get('COLAB_RELEASE_TAG') is not None


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Downloads:
    """The models' files, downloaded once per runtime (aria2c, several connections per file) into ComfyUI's models folder.
    Hugging Face gets the HF_TOKEN secret and Civitai the CIVITAI_TOKEN one, for files that need an account."""

    def __init__(self, models: str, hf_token: str | None = None, civitai_token: str | None = None):
        self.models = models
        self.hf_token = hf_token or None
        self.civitai_token = civitai_token or None
        self.sizes: dict[str, int] = {}

    @staticmethod
    def host(url: str) -> str:
        return (urllib.parse.urlparse(url).hostname or '').lower()

    def headers(self, url: str) -> dict:
        headers = {'User-Agent': USER_AGENT}
        if self.hf_token and self.host(url) in ('huggingface.co', 'hf.co'):
            headers['Authorization'] = 'Bearer ' + self.hf_token
        return headers

    def source(self, url: str) -> str:
        """The address to download from: Civitai takes its token in the address (its files redirect to storage that
        refuses other credentials)."""
        if self.civitai_token and self.host(url) in ('civitai.com', 'www.civitai.com', 'civitai.green'):
            return url + ('&' if '?' in url else '?') + 'token=' + urllib.parse.quote(self.civitai_token)
        return url

    def hide(self, text: str) -> str:
        for secret in (self.hf_token, self.civitai_token):
            if secret:
                text = text.replace(secret, '***').replace(urllib.parse.quote(secret), '***')
        return text

    def path(self, folder: str, name: str) -> str:
        return os.path.join(self.models, folder, name)

    def complete(self, folder: str, name: str) -> bool:
        path = self.path(folder, name)
        return os.path.isfile(path) and not os.path.exists(path + '.aria2') and os.path.getsize(path) > 0

    def size(self, url: str, guess: float) -> int:
        if url in self.sizes:
            return self.sizes[url]
        # Civitai answers with a redirect to signed storage, which may refuse a HEAD: its answer is enough.
        opener = urllib.request.build_opener(_NoRedirect) if 'civitai' in self.host(url) else urllib.request.build_opener()
        try:
            with opener.open(urllib.request.Request(self.source(url), method='HEAD', headers=self.headers(url)), timeout=30) as response:
                size = int(response.headers.get('Content-Length') or 0)
                if 'text/html' in (response.headers.get('Content-Type') or ''):
                    raise RuntimeError(f'{url} is a web page, not a file. Use the link of the file itself.')
        except urllib.error.HTTPError as error:
            if error.code in (301, 302, 303, 307, 308):
                size = 0
            elif error.code in (401, 403):
                if 'civitai' in self.host(url):
                    raise RuntimeError(f'Civitai refused {url} (HTTP {error.code}). This file needs a Civitai account: add a CIVITAI_TOKEN '
                                       'secret in Colab with an API key from civitai.com (Account settings › API keys).') from None
                if 'huggingface' in self.host(url) or self.host(url) == 'hf.co':
                    raise RuntimeError(f'Hugging Face refused {url.rsplit("/", 1)[-1]} (HTTP {error.code}). This model asks you to accept its '
                                       'license on its Hugging Face page and an HF_TOKEN secret in Colab.') from None
                raise RuntimeError(f'{self.host(url)} refused {url.rsplit("/", 1)[-1]} (HTTP {error.code}).') from None
            elif error.code == 404:
                raise RuntimeError(f'{url} was not found (HTTP 404). Check the link.') from None
            else:
                size = 0
        except RuntimeError:
            raise
        except Exception:
            size = 0
        self.sizes[url] = size or int(guess * 1e9)
        return self.sizes[url]

    def ensure(self, files: list[tuple[str, str, str, float]], say) -> None:
        """files: (folder, name, url, approximate GB). say(message, done_bytes, total_bytes) reports the progress."""
        missing = [f for f in files if not self.complete(f[0], f[1])]
        if not missing:
            return
        total = sum(self.size(url, guess) for _, _, url, guess in missing)
        free = shutil.disk_usage(self.models).free
        have = sum(os.path.getsize(self.path(f, n)) for f, n, _, _ in missing if os.path.isfile(self.path(f, n)))
        if total - have > free - 2e9:
            raise RuntimeError(f'Not enough disk in the runtime for the models: {(total - have) / 1e9:.1f} GB needed, {free / 1e9:.1f} GB free.')
        names = ', '.join(n for _, n, _, _ in missing)
        log(f'Downloading {total / 1e9:.1f} GB: {names}')
        for folder, _, _, _ in missing:
            os.makedirs(os.path.join(self.models, folder), exist_ok=True)
        if not shutil.which('aria2c') and shutil.which('apt-get'):
            sh(['apt-get', 'install', '-y', '-qq', 'aria2'], timeout=300, check=False)
        if shutil.which('aria2c'):
            self._aria2(missing, total, say)
        else:
            for folder, name, url, _ in missing:
                self._urllib(folder, name, url, total, missing, say)
        for folder, name, _, _ in missing:
            if not self.complete(folder, name):
                raise RuntimeError(f'The download of {name} did not finish.')

    def _done(self, missing) -> int:
        return sum(os.path.getsize(self.path(f, n)) for f, n, _, _ in missing if os.path.isfile(self.path(f, n)))

    def _aria2(self, missing, total: int, say) -> None:
        listing = os.path.join(self.models, '.atelier-downloads.txt')
        with open(listing, 'w') as out:
            for folder, name, url, _ in missing:
                out.write(f'{self.source(url)}\n  dir={os.path.join(self.models, folder)}\n  out={name}\n')
                if 'Authorization' in self.headers(url):
                    out.write(f'  header=Authorization: {self.headers(url)["Authorization"]}\n')
        process = subprocess.Popen(['aria2c', '-i', listing, '-j', '4', '-x', '16', '-s', '16', '-k', '4M', '--file-allocation=none',
                                    '--continue=true', '--auto-file-renaming=false', '--allow-overwrite=true', '--max-tries=8',
                                    '--retry-wait=5', '--console-log-level=error', '--summary-interval=0', '--download-result=hide'],
                                   stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
        output: list[str] = []
        reader = threading.Thread(target=lambda: output.extend(process.stdout), daemon=True)
        reader.start()
        while process.poll() is None:
            say('download', self._done(missing), total)
            time.sleep(3)
        reader.join(5)
        os.remove(listing)
        if process.returncode != 0:
            raise RuntimeError('The download of the models failed: ' + self.hide(''.join(output).strip())[-600:])
        say('download', total, total)

    def _urllib(self, folder: str, name: str, url: str, total: int, missing, say) -> None:
        target = self.path(folder, name)
        with urllib.request.urlopen(urllib.request.Request(self.source(url), headers=self.headers(url)), timeout=60) as response, \
                open(target + '.part', 'wb') as out:
            last = 0.0
            while chunk := response.read(8 << 20):
                out.write(chunk)
                if time.time() - last > 3:
                    last = time.time()
                    say('download', self._done(missing) + out.tell(), total)
        os.replace(target + '.part', target)


class Comfy:
    """ComfyUI, installed in the runtime and listening on 127.0.0.1 only."""

    PHASES = {'UNETLoader': 'loading', 'CLIPLoader': 'loading', 'VAELoader': 'loading', 'LoraLoaderModelOnly': 'loading',
              'LoadImage': 'loading', 'MiniMaxH3ImageToVideo': 'encoding', 'MiniMaxH3ReferenceToVideo': 'encoding',
              'SamplerCustomAdvanced': 'generating', 'VAEDecode': 'decoding', 'VAEDecodeAudio': 'decoding',
              'CreateVideo': 'saving', 'SaveVideo': 'saving', 'MiniMaxH3ImageConditioning': 'encoding', 'KSampler': 'generating',
              'SaveImage': 'saving', 'TextGenerateV2': 'planning',
              # The songs (Atelier's Audio tab): the planners write the song's codes or score first, then it is sampled.
              'CheckpointLoaderSimple': 'loading', 'DualCLIPLoader': 'loading', 'AudioEncoderLoader': 'loading', 'LoadAudio': 'loading',
              'TextEncodeAceStepAudio1.5': 'planning', 'YuE2GenerateABC': 'planning', 'YuE2GenerateMusic': 'generating',
              'MiniMaxMusic3TextEncode': 'planning', 'SheetSage2AudioToABC': 'preparing', 'VAEEncodeAudio': 'encoding',
              'CLIPTextEncode': 'encoding', 'VAEDecodeAudioTiled': 'decoding', 'SaveAudio': 'saving',
              # The 3D models: the object cut out (and its perspective measured), read, sampled in passes, decoded, then a
              # mesh is remeshed, unwrapped and baked into textures (texturing), or a splat rendered once for the cover.
              'LoadBackgroundRemovalModel': 'loading', 'CLIPVisionLoader': 'loading', 'LoadMoGeModel': 'loading',
              'RemoveBackground': 'preparing', 'ImageCropToMask': 'preparing', 'MoGeInference': 'preparing', 'MoGeGeometryToFOV': 'preparing',
              'TripoSplatPreprocessImage': 'preparing', 'Pixal3DConditioning': 'encoding', 'Pixal3DMultiViewConditioning': 'encoding',
              'Trellis2Conditioning': 'encoding', 'TripoSplatConditioning': 'encoding', 'VaeDecodeStructureTrellis2': 'decoding',
              'VaeDecodeShapeTrellis': 'decoding', 'VaeDecodeTextureTrellis': 'decoding', 'VAEDecodeTripoSplat': 'decoding',
              'RemeshMesh': 'texturing', 'DecimateMesh': 'texturing', 'MeshSmoothNormals': 'texturing', 'UnwrapMesh': 'texturing',
              'BakeTextureFromVoxel': 'texturing', 'BakeNormalMapFromMesh': 'texturing', 'BakeAmbientOcclusion': 'texturing',
              'ApplyTextureToMesh': 'texturing', 'MeshToFile3D': 'saving', 'SplatToFile3D': 'saving', 'SaveGLB': 'saving', 'RenderSplat': 'saving'}
    # The nodes whose steps are the progress of a request.
    SAMPLERS = ('SamplerCustomAdvanced', 'KSampler', 'TextGenerateV2', 'YuE2GenerateMusic', 'YuE2GenerateABC')

    def __init__(self, root: str, port: int = 8188, ref: str = COMFY_REF):
        self.root = root
        self.port = port
        self.ref = ref
        self.process: subprocess.Popen | None = None
        # The files every output node of the latest run saved, by node (a 3D model's file and its cover).
        self.saved: dict[str, str] = {}
        self.log_path = os.path.join(os.path.dirname(root.rstrip('/')) or '.', 'comfyui.log')

    @property
    def models(self) -> str:
        return os.path.join(self.root, 'models')

    def install(self, say) -> None:
        if not os.path.isfile(os.path.join(self.root, 'main.py')):
            say('Installing ComfyUI ' + self.ref)
            sh(['git', 'clone', '--quiet', '--depth', '1', '--branch', self.ref, COMFY_REPO, self.root], timeout=600)
        say('Installing ComfyUI\'s packages')
        sh([sys.executable, '-m', 'pip', 'install', '-q', '-r', os.path.join(self.root, 'requirements.txt'), 'websocket-client'], timeout=1800)
        # The int8 and nvfp4 kernels of comfy-kitchen need a PyTorch built for CUDA 13; with an older one they run slower.
        # A newer GPU than the PyTorch build knows (a G4's Blackwell, sm_120) needs at least a CUDA 12.8 build to run at all.
        _, _, driver = gpu_info()
        probe = ('import json,torch;c=torch.cuda.get_device_capability() if torch.cuda.is_available() else None;'
                 'print(json.dumps([torch.__version__,torch.version.cuda,"sm_%d%d"%c if c else "",torch.cuda.get_arch_list() if c else []]))')
        version, built, arch, archs = json.loads(sh([sys.executable, '-c', probe], timeout=300).strip().splitlines()[-1])
        cuda = tuple(int(x) for x in (built or '0.0').split('.')[:2])
        if cuda < (13, 0) and driver is not None and driver >= (13, 0):
            say(f'Updating PyTorch {version} (CUDA {built}) to a CUDA 13 build')
            sh([sys.executable, '-m', 'pip', 'install', '-q', '--upgrade', 'torch', 'torchvision', 'torchaudio', '--index-url',
                'https://download.pytorch.org/whl/cu130'], timeout=1800)
        elif not runs_on(arch, archs) and cuda < (12, 8):
            say(f'PyTorch {version} (CUDA {built}) has no kernels for this GPU ({arch}): installing a CUDA 12.8 build')
            sh([sys.executable, '-m', 'pip', 'install', '-q', '--upgrade', 'torch', 'torchvision', 'torchaudio', '--index-url',
                'https://download.pytorch.org/whl/cu128'], timeout=1800)
        elif cuda < (13, 0):
            log(f'PyTorch {version} uses CUDA {built} and the driver does not support CUDA 13: the quantized models run slower.')

    def start(self, say) -> None:
        if self.alive():
            return
        say('Starting ComfyUI')
        logfile = open(self.log_path, 'ab')
        self.process = subprocess.Popen([sys.executable, 'main.py', '--listen', '127.0.0.1', '--port', str(self.port),
                                         '--disable-auto-launch', '--preview-method', 'none', '--disable-metadata'],
                                        cwd=self.root, stdout=logfile, stderr=subprocess.STDOUT)
        until = time.time() + 900
        while time.time() < until:
            if self.process.poll() is not None:
                raise RuntimeError('ComfyUI stopped while starting: ' + self.log_tail())
            try:
                self.get('/system_stats', timeout=5)
                return
            except Exception:
                time.sleep(2)
        raise RuntimeError('ComfyUI did not start in 15 minutes: ' + self.log_tail())

    def alive(self) -> bool:
        return self.process is not None and self.process.poll() is None

    def stop(self) -> None:
        if self.alive():
            self.process.terminate()
            try:
                self.process.wait(20)
            except subprocess.TimeoutExpired:
                self.process.kill()

    def log_tail(self, lines: int = 12) -> str:
        try:
            with open(self.log_path, 'rb') as f:
                f.seek(max(0, os.path.getsize(self.log_path) - 20000))
                text = f.read().decode('utf-8', 'replace')
            return ' | '.join(line.strip() for line in text.strip().splitlines()[-lines:])[-900:]
        except OSError:
            return ''

    def url(self, path: str) -> str:
        return f'http://127.0.0.1:{self.port}{path}'

    def get(self, path: str, timeout: float = 30):
        with urllib.request.urlopen(self.url(path), timeout=timeout) as response:
            return json.loads(response.read())

    def post(self, path: str, body: dict, timeout: float = 60):
        request = urllib.request.Request(self.url(path), data=json.dumps(body).encode(), headers={'Content-Type': 'application/json'})
        try:
            with urllib.request.urlopen(request, timeout=timeout) as response:
                text = response.read()
                return json.loads(text) if text.strip() else {}
        except urllib.error.HTTPError as error:
            text = error.read().decode('utf-8', 'replace')
            try:
                detail = json.loads(text)
            except ValueError:
                detail = text
            raise ComfyRefused(detail) from None

    def input_dir(self) -> str:
        path = os.path.join(self.root, 'input')
        os.makedirs(path, exist_ok=True)
        return path

    def interrupt(self, prompt_id: str) -> None:
        for path, body in (('/interrupt', {'prompt_id': prompt_id}), ('/queue', {'delete': [prompt_id]})):
            try:
                self.post(path, body, timeout=10)
            except Exception:
                pass

    def run(self, graph: dict, output: str, report, cancelled, timeout: float = JOB_TIMEOUT, what: str = 'video') -> str:
        """Runs a workflow (API format) and returns the path of the file its output node saved, or the text it shows
        (PreviewAny). what names the result in the messages: video, picture, sound, 3D model or prompt. The first file
        of every output node is in self.saved afterwards."""
        if not self.alive():
            raise RuntimeError('ComfyUI is not running: ' + self.log_tail())
        self.saved = {}
        client = uuid.uuid4().hex
        socket = None
        try:
            import websocket  # websocket-client, installed with ComfyUI's packages
            socket = websocket.create_connection(f'ws://127.0.0.1:{self.port}/ws?clientId={client}', timeout=3)
        except Exception as error:
            log(f'No live progress from ComfyUI ({error}); checking every few seconds instead.')
        try:
            answer = self.post('/prompt', {'prompt': graph, 'client_id': client})
            prompt_id = answer['prompt_id']
            started = time.time()
            # Every node that counts steps shows them (a song plans its score, then makes its tokens, then samples).
            samplers = {k for k, v in graph.items() if v['class_type'] in self.SAMPLERS}
            report('loading')
            while True:
                if cancelled():
                    self.interrupt(prompt_id)
                    raise Cancelled()
                if time.time() - started > timeout:
                    self.interrupt(prompt_id)
                    raise RuntimeError(f'The {what} took more than {int(timeout // 60)} minutes.')
                if not self.alive():
                    raise RuntimeError(f'ComfyUI stopped while making the {what} (often out of memory): ' + self.log_tail())
                if socket is None:
                    time.sleep(3)
                    report(None)
                    if self._finished(prompt_id):
                        break
                    continue
                try:
                    message = socket.recv()
                except Exception as error:
                    if type(error).__name__ == 'WebSocketTimeoutException':
                        report(None)
                        if time.time() - started > 30 and int(time.time()) % 15 == 0 and self._finished(prompt_id):
                            break
                        continue
                    log(f'Lost the live progress from ComfyUI ({error}).')
                    socket = None
                    continue
                if not isinstance(message, str):
                    continue
                event = json.loads(message)
                kind, data = event.get('type'), event.get('data') or {}
                if data.get('prompt_id') not in (None, prompt_id):
                    continue
                if kind == 'executing':
                    node = data.get('node')
                    if node is None:
                        break
                    report(self.PHASES.get(graph.get(str(node), {}).get('class_type', ''), None))
                elif kind == 'progress' and str(data.get('node')) in samplers:
                    node = str(data.get('node'))
                    report(self.PHASES.get(graph[node]['class_type'], 'generating'), int(data.get('value', 0)), int(data.get('max', 0)))
                elif kind == 'execution_error':
                    raise RuntimeError(self._error(data, what))
                elif kind == 'execution_interrupted':
                    raise Cancelled()
                elif kind == 'execution_success':
                    break
            history = self.get(f'/history/{prompt_id}').get(prompt_id) or {}
            status = history.get('status') or {}
            if status.get('status_str') == 'error':
                for name, data in status.get('messages') or []:
                    if name == 'execution_error':
                        raise RuntimeError(self._error(data, what))
                raise RuntimeError(f'ComfyUI could not make the {what}: ' + self.log_tail())
            outputs = history.get('outputs') or {}
            result = outputs.get(output, {})
            if what == 'prompt':
                text = result.get('text') or []
                if not text or not isinstance(text[0], str):
                    raise RuntimeError('ComfyUI finished without the prompt: ' + self.log_tail())
                return text[0]
            for node, shown in outputs.items():
                path = self._file(shown)
                if path:
                    self.saved[str(node)] = path
            path = self._file(result)
            if not path:
                raise RuntimeError(f'ComfyUI finished without a {what}: ' + self.log_tail())
            return path
        finally:
            if socket is not None:
                try:
                    socket.close()
                except Exception:
                    pass

    def _file(self, shown: dict) -> str:
        """The first file an output node saved (images, audio, a 3D file: each is a list of {filename, subfolder, type})."""
        for key in ('images', 'audio', '3d', 'gifs', 'files'):
            files = shown.get(key) if isinstance(shown, dict) else None
            if isinstance(files, list) and files and isinstance(files[0], dict) and files[0].get('filename'):
                return os.path.join(self.root, files[0].get('type') or 'output', files[0].get('subfolder') or '', files[0]['filename'])
        for files in (shown.values() if isinstance(shown, dict) else []):
            if isinstance(files, list) and files and isinstance(files[0], dict) and files[0].get('filename'):
                return os.path.join(self.root, files[0].get('type') or 'output', files[0].get('subfolder') or '', files[0]['filename'])
        return ''

    def _finished(self, prompt_id: str) -> bool:
        try:
            return prompt_id in self.get(f'/history/{prompt_id}', timeout=10)
        except Exception:
            return False

    @staticmethod
    def _error(data: dict, what: str = 'video') -> str:
        message = str(data.get('exception_message') or 'unknown error').strip()
        node = data.get('node_type') or ''
        if 'out of memory' in message.lower() or 'OutOfMemory' in str(data.get('exception_type')):
            if what == 'video':
                return f'The GPU ran out of memory ({node}). Try 480p, a shorter video or a GPU with more memory (A100 80 GB).'
            if what == 'sound':
                return f'The GPU ran out of memory ({node}). Try a shorter song, the lighter quality or a GPU with more memory.'
            if what == '3D model':
                return f'The GPU ran out of memory ({node}). Try the standard quality, a splat model (Idol, TripoSplat) or a GPU with more memory (A100 80 GB or G4).'
            return f'The GPU ran out of memory ({node}). Try a lower quality, fewer pictures or a GPU with more memory (A100 80 GB).'
        return f'{node}: {message}'[:500]


class ComfyRefused(RuntimeError):
    """ComfyUI refused the workflow (an invalid input, a missing model file)."""

    def __init__(self, detail):
        if isinstance(detail, dict):
            parts = [str((detail.get('error') or {}).get('message') or '')]
            for node, info in (detail.get('node_errors') or {}).items():
                for error in info.get('errors', []):
                    parts.append(f'{info.get("class_type", node)}: {error.get("message")} {error.get("details", "")}'.strip())
            detail = '; '.join(p for p in parts if p)
        super().__init__('ComfyUI refused the workflow: ' + str(detail)[:600])


# ---------------------------------------------------------------------------------------------------------------------
# The models
# ---------------------------------------------------------------------------------------------------------------------

def image_size(data: bytes) -> tuple[int, int]:
    """Width and height of a PNG, JPEG, WebP or GIF, read from its header."""
    if data[:8] == b'\x89PNG\r\n\x1a\n':
        return int.from_bytes(data[16:20], 'big'), int.from_bytes(data[20:24], 'big')
    if data[:6] in (b'GIF87a', b'GIF89a'):
        return int.from_bytes(data[6:8], 'little'), int.from_bytes(data[8:10], 'little')
    if data[:4] == b'RIFF' and data[8:12] == b'WEBP':
        chunk = data[12:16]
        if chunk == b'VP8X':
            return 1 + int.from_bytes(data[24:27], 'little'), 1 + int.from_bytes(data[27:30], 'little')
        if chunk == b'VP8L':
            bits = int.from_bytes(data[21:25], 'little')
            return 1 + (bits & 0x3FFF), 1 + ((bits >> 14) & 0x3FFF)
        return int.from_bytes(data[26:28], 'little') & 0x3FFF, int.from_bytes(data[28:30], 'little') & 0x3FFF
    if data[:2] == b'\xff\xd8':
        at = 2
        while at + 9 < len(data):
            if data[at] != 0xFF:
                at += 1
                continue
            marker = data[at + 1]
            if marker in (0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF):
                return int.from_bytes(data[at + 7:at + 9], 'big'), int.from_bytes(data[at + 5:at + 7], 'big')
            if marker in (0xD8, 0x01) or 0xD0 <= marker <= 0xD7:
                at += 2
                continue
            at += 2 + int.from_bytes(data[at + 2:at + 4], 'big')
    raise ValueError('Unknown picture format.')


AUDIO_EXTENSIONS = {'mpeg': 'mp3', 'mp3': 'mp3', 'wav': 'wav', 'x-wav': 'wav', 'wave': 'wav', 'vnd.wave': 'wav', 'ogg': 'ogg', 'mp4': 'm4a',
                    'x-m4a': 'm4a', 'm4a': 'm4a', 'aac': 'aac', 'flac': 'flac', 'x-flac': 'flac', 'webm': 'webm'}


def decode_data_url(url: str, kind: str = 'image') -> tuple[bytes, str]:
    """The bytes of a picture (or a sound) sent as a data URL, and the file extension that fits them."""
    if kind == 'audio':
        match = re.match(r'^data:audio/([\w.+-]+);base64,(.*)$', url, re.S)
        if not match:
            raise ValueError('A sound of the request is not a data URL.')
        return base64.b64decode(match[2]), AUDIO_EXTENSIONS.get(match[1], 'bin')
    match = re.match(r'^data:image/(png|jpeg|webp|gif);base64,(.*)$', url, re.S)
    if not match:
        raise ValueError('A picture of the request is not a data URL.')
    return base64.b64decode(match[2]), {'jpeg': 'jpg'}.get(match[1], match[1])


def canvas(width: float, height: float, megapixels: float) -> tuple[int, int]:
    """A width and height of this shape with about this many pixels, multiples of 32 (as ComfyUI's ResolutionSelector)."""
    scale = math.sqrt(megapixels * 1024 * 1024 / (width * height))
    return max(32, round(width * scale / 32) * 32), max(32, round(height * scale / 32) * 32)


class Engine:
    """A model. id matches the one in Atelier (Gpu::engines for videos, Gpu::imageEngines for pictures, Audio::engines for
    voices and songs). min_mb: the least GPU memory it runs in (0: none needed); comfy: it runs in ComfyUI."""
    id = ''
    label = ''
    kind = 'video'
    min_mb = 0
    comfy = False

    def files(self, job: dict) -> list[tuple[str, str, str, float]]:
        return []

    def preload(self) -> list[tuple[str, str, str, float]]:
        """The files to download when the worker starts, so the first request does not wait for them."""
        return []

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        raise NotImplementedError


# Videos and sounds -----------------------------------------------------------------------------------------------------

FPS = 24
# The clip of a video's end that a continuation starts from: H3 anchors clips of 5, 22, 39... frames (17k + 5).
GUIDE_FRAMES = 22


def ffmpeg(args: list[str], timeout: float = 900) -> None:
    sh(['ffmpeg', '-y', '-v', 'error', *args], timeout=timeout)


def has_audio(path: str) -> bool:
    data = json.loads(sh(['ffprobe', '-v', 'error', '-print_format', 'json', '-show_streams', path], timeout=120))
    return any(s.get('codec_type') == 'audio' for s in data.get('streams', []))


def fill(width: int, height: int) -> str:
    """An ffmpeg filter that scales a video to cover width x height and crops the rest from the middle."""
    return f'scale={width}:{height}:force_original_aspect_ratio=increase,crop={width}:{height},setsar=1'


def clip(source: str, target: str, *, start: float = 0.0, duration: float | None = None, size: tuple[int, int] | None = None,
         sound: bool = True, silence: bool = False) -> bool:
    """A piece of a video at 24 fps (covering size, when given) as H.264 with AAC sound. silence: a silent track when the
    video has none, so every reference video has one. Returns whether the piece has sound."""
    audio = sound and has_audio(source)
    vf = f'fps={FPS}' + (',' + fill(*size) if size else '')
    args = ['-ss', f'{max(0.0, start):.3f}', '-i', source]
    if sound and not audio and silence:
        args += ['-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo']
    if duration is not None:
        args += ['-t', f'{duration:.3f}']
    args += ['-map', '0:v:0', '-vf', vf, '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '14', '-pix_fmt', 'yuv420p']
    if audio:
        args += ['-map', '0:a:0', '-c:a', 'aac', '-b:a', '192k', '-ar', '48000', '-ac', '2']
    elif sound and silence:
        args += ['-map', '1:a:0', '-c:a', 'aac', '-b:a', '64k', '-shortest']
    ffmpeg(args + [target])
    return audio or (sound and silence)


def tail(source: str, target: str, size: tuple[int, int]) -> bool:
    """The last GUIDE_FRAMES frames of a video at 24 fps, with the sound under them: where a continuation starts."""
    piece = target + '.end.mp4'
    duration = probe(source)['duration']
    clip(source, piece, start=max(0.0, duration - GUIDE_FRAMES / FPS - 1.0), size=size)
    frames = probe(piece)['frames']
    first = max(0, frames - GUIDE_FRAMES)
    audio = has_audio(piece)
    graph = f'[0:v]trim=start_frame={first},setpts=PTS-STARTPTS[v]' + (f';[0:a]atrim=start={first / FPS:.4f},asetpts=PTS-STARTPTS[a]' if audio else '')
    ffmpeg(['-i', piece, '-filter_complex', graph, '-map', '[v]', *(['-map', '[a]'] if audio else []), '-c:v', 'libx264', '-preset', 'veryfast',
            '-crf', '12', '-pix_fmt', 'yuv420p', *(['-c:a', 'aac', '-b:a', '192k'] if audio else []), target])
    os.remove(piece)
    return audio


def audio_file(source: str, target: str, *, duration: float | None = None) -> None:
    """A sound as 48 kHz stereo WAV, cut to duration when given."""
    ffmpeg(['-i', source, *(['-t', f'{duration:.3f}'] if duration else []), '-vn', '-ar', '48000', '-ac', '2', '-c:a', 'pcm_s16le', target])


def join(first: str, second: str, target: str, overlap: int = GUIDE_FRAMES) -> None:
    """The video that was continued and its continuation as one: the continuation begins on the last frames of the first
    one (the guide), so those frames are taken from the continuation only. Sizes follow the continuation's."""
    info = probe(second)
    keep = max(0.0, probe(first)['duration'] - overlap / FPS)
    inputs = ['-i', first, '-i', second]
    a0 = '0:a' if has_audio(first) else None
    a1 = '1:a' if has_audio(second) else None
    if a0 is None:
        inputs += ['-f', 'lavfi', '-t', f'{keep:.3f}', '-i', 'anullsrc=r=48000:cl=stereo']
        a0 = f'{inputs.count("-i") - 1}:a'
    if a1 is None:
        inputs += ['-f', 'lavfi', '-t', f'{info["duration"]:.3f}', '-i', 'anullsrc=r=48000:cl=stereo']
        a1 = f'{inputs.count("-i") - 1}:a'
    graph = (f'[0:v]fps={FPS},{fill(info["width"], info["height"])},trim=end={keep:.4f},setpts=PTS-STARTPTS[v0];'
             f'[{a0}]aresample=48000,aformat=channel_layouts=stereo,atrim=end={keep:.4f},asetpts=PTS-STARTPTS[a0];'
             f'[1:v]fps={FPS},setsar=1,setpts=PTS-STARTPTS[v1];[{a1}]aresample=48000,aformat=channel_layouts=stereo,asetpts=PTS-STARTPTS[a1];'
             '[v0][a0][v1][a1]concat=n=2:v=1:a=1[v][a]')
    ffmpeg([*inputs, '-filter_complex', graph, '-map', '[v]', '-map', '[a]', '-c:v', 'libx264', '-preset', 'medium', '-crf', '16',
            '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '192k', '-movflags', '+faststart', target])


def with_sound_of(video: str, source: str, target: str) -> bool:
    """The video with the sound of source (from its start, padded with silence, cut to the video's length). False when
    source has no sound: then the video keeps its own."""
    if not has_audio(source):
        return False
    duration = probe(video)['duration']
    ffmpeg(['-i', video, '-i', source, '-map', '0:v:0', '-map', '1:a:0', '-c:v', 'copy', '-af', 'apad', '-t', f'{duration + 0.5 / FPS:.3f}',
            '-c:a', 'aac', '-b:a', '192k', '-movflags', '+faststart', target])
    return True


# What a request brings -------------------------------------------------------------------------------------------------

def moment(at) -> float:
    return math.inf if at == 'end' else float(at or 0)


class Inputs:
    """The pictures, videos and sounds of a request, saved as files. pictures: role, at, path, width, height; videos:
    role, path, info (probe); sounds: role, at, path. Labels follow Atelier's VideoPrompt::labels: reference pictures
    first, then the pinned ones by moment (<Picture n>); videos and sounds in order."""

    def __init__(self, job: dict):
        self.options = job.get('options') or {}
        self.pictures: list[dict] = []
        self.videos: list[dict] = []
        self.sounds: list[dict] = []
        self.files: list[str] = []

    @classmethod
    def describe(cls, job: dict) -> 'Inputs':
        """The inputs as listed in the request, without their files: enough to plan the workflow and its downloads."""
        inputs = cls(job)
        for entry in job.get('inputs') or []:
            item = {'role': entry.get('role'), 'at': entry.get('at'), 'path': '', 'width': 0, 'height': 0, 'info': {}}
            {'image': inputs.pictures, 'video': inputs.videos, 'audio': inputs.sounds}.get(entry.get('kind'), []).append(item)
        return inputs

    @classmethod
    def fetch(cls, worker: 'Worker', job: dict, folder: str, report) -> 'Inputs':
        """Saves the request's inputs in folder: pictures and sounds from the request, videos downloaded from Atelier."""
        inputs = cls(job)
        os.makedirs(folder, exist_ok=True)
        entries = job.get('inputs') or []
        total = sum(int(e.get('size') or 0) for e in entries if e.get('kind') == 'video')
        done = 0
        for n, entry in enumerate(entries):
            kind, base = entry.get('kind'), os.path.join(folder, f'atelier-{job["id"]}-{n}')
            if kind == 'image':
                data, extension = decode_data_url(entry.get('data', ''))
                path = f'{base}.{extension}'
                with open(path, 'wb') as out:
                    out.write(data)
                width, height = image_size(data)
                inputs.pictures.append({'role': entry.get('role'), 'at': entry.get('at'), 'path': path, 'width': width, 'height': height})
            elif kind == 'audio':
                data, extension = decode_data_url(entry.get('data', ''), 'audio')
                path = f'{base}.{extension}'
                with open(path, 'wb') as out:
                    out.write(data)
                inputs.sounds.append({'role': entry.get('role'), 'at': entry.get('at'), 'path': path})
            elif kind == 'video':
                path = f'{base}.{"webm" if entry.get("mime") == "video/webm" else "mp4"}'
                size = int(entry.get('size') or 0)
                with open(path, 'wb') as out:
                    offset = 0
                    while offset < size:
                        data = worker.api.fetch('media', {'job': job['id'], 'index': entry['index'], 'offset': offset})
                        if not data:
                            raise RuntimeError('Atelier sent an empty piece of a video.')
                        out.write(data)
                        offset += len(data)
                        done += len(data)
                        report('preparing', done, total)
                inputs.videos.append({'role': entry.get('role'), 'path': path, 'info': probe(path)})
            else:
                continue
            inputs.files.append(path)
        return inputs

    def clean(self) -> None:
        for path in self.files:
            try:
                os.remove(path)
            except OSError:
                pass

    @property
    def mode(self) -> str:
        return self.options.get('mode', 'new')

    @property
    def op(self) -> str:
        return self.options.get('op', '') if self.mode == 'video' else ''

    @property
    def source(self) -> dict | None:
        return next((v for v in self.videos if v['role'] == 'source'), None)

    def ordered_pictures(self) -> list[dict]:
        refs = [p for p in self.pictures if p['role'] == 'ref']
        keys = sorted((p for p in self.pictures if p['role'] == 'key'), key=lambda p: moment(p['at']))
        return refs + keys

    def base(self) -> bool:
        """Whether the request fits the first/last frame model (FL2VA): a new video with no inputs but pictures pinned at
        its start or its end."""
        return self.mode == 'new' and not self.videos and not self.sounds and all(
            p['role'] == 'key' and (p['at'] == 'end' or float(p['at'] or 0) == 0) for p in self.pictures)


class H3(Engine):
    """MiniMax H3 (33B, video with stereo sound) in ComfyUI, from the official templates (comfyui-workflow-templates):
    fast = Pika H3 Flex LoRA, 6 steps of lcm on its own sigmas; balanced = the Turbo LoRA (8 steps; 4 for references);
    max = the full model, 20 steps. Text and first/last frames use the FL2VA transformer; everything else (references,
    pictures pinned anywhere, videos and sounds) the REF2VA one, with MiniMaxH3AddGuide for what is pinned at a moment.
    From a video: continue it (its last frames and sound anchored at the start), follow its movement with the Fun
    ControlNet (pose, depth or edges), or replace a part of it (SAM 3 finds it, the ControlNet repaints only there)."""
    id = 'h3'
    label = 'MiniMax H3'
    min_mb = MIN_GPU_MB
    comfy = True
    HF = 'https://huggingface.co/Comfy-Org/MiniMax-H3/resolve/main/'
    FILES = {
        'fl2va': ('diffusion_models', 'minimax_h3_fl2va_pruned_int8_convrot.safetensors', HF + 'diffusion_models/', 21.0),
        'ref2va': ('diffusion_models', 'minimax_h3_ref2va_pruned_int8_convrot.safetensors', HF + 'diffusion_models/', 21.0),
        'clip': ('text_encoders', 'qwen3vl_32b_minimax_h3_nvfp4_awq.safetensors', HF + 'text_encoders/', 15.7),
        'vae': ('vae', 'minimax_h3_video_vae_int8_convrot.safetensors', HF + 'vae/', 2.8),
        'audio_vae': ('vae', 'minimax_h3_audio_vae_fp32.safetensors', HF + 'vae/', 0.6),
        'flex_fl2va': ('loras', 'pika_h3_flex_fl2va_v1_bf16.safetensors', HF + 'loras/', 2.0),
        'flex_ref2va': ('loras', 'pika_h3_flex_ref2va_v1_bf16.safetensors', HF + 'loras/', 2.0),
        'turbo_fl2va': ('loras', 'minimax_h3_fl2v_turbo_8step_v1.0_comfyui_bf16.safetensors', 'https://huggingface.co/lightx2v/Minimax-h3-Turbo/resolve/main/', 2.0),
        'turbo_ref2va': ('loras', 'minimax_h3_ref2v_turbo_4step_v0.1_comfyui_bf16.safetensors', HF + 'loras/', 2.0),
        'control': ('model_patches', 'minimax_h3_fun_controlnet_union_pruned_int8_convrot.safetensors', HF + 'model_patches/', 2.3),
        'sdpose': ('checkpoints', 'sdpose_wholebody_fp16.safetensors', 'https://huggingface.co/Comfy-Org/SDPose/resolve/main/checkpoints/', 1.9),
        'detector': ('diffusion_models', 'rt_detr_v4-x-hgnet_fp16.safetensors', 'https://huggingface.co/Comfy-Org/SDPose/resolve/main/diffusion_models/', 0.13),
        'depth': ('geometry_estimation', 'depth_anything_3_mono_large.safetensors', 'https://huggingface.co/Comfy-Org/Depth-Anything-3/resolve/main/geometry_estimation/', 1.35),
        'sam': ('checkpoints', 'sam3.1_multiplex_fp16.safetensors', 'https://huggingface.co/Comfy-Org/sam3.1/resolve/main/checkpoints/', 1.75),
    }
    OP_FILES = {'pose': ['control', 'sdpose', 'detector'], 'depth': ['control', 'depth'], 'edges': ['control'], 'replace': ['control', 'sam']}
    MEGAPIXELS = {'480p': 0.4, '768p': 0.98}
    ASPECTS = {'16:9': (16, 9), '9:16': (9, 16), '1:1': (1, 1), '4:3': (4, 3), '3:4': (3, 4), '3:2': (3, 2), '2:3': (2, 3), '21:9': (21, 9)}
    FPS = FPS
    FLEX_SIGMAS = '1.0, 0.972973, 0.923077, 0.8, 0.571429, 0.333333, 0.0'
    # The reference videos together, and the reference sounds together, last at most this long (MiniMax's limits).
    REFERENCE_SECONDS = 15.0

    def _file(self, key: str) -> tuple[str, str, str, float]:
        folder, name, base, size = self.FILES[key]
        return folder, name, base + name, size

    def _keys(self, base: bool, quality: str, op: str = '') -> list[str]:
        kind = 'fl2va' if base else 'ref2va'
        keys = [kind, 'clip', 'vae', 'audio_vae']
        if quality in ('fast', 'balanced'):
            keys.append(('flex_' if quality == 'fast' else 'turbo_') + kind)
        return keys + self.OP_FILES.get(op, [])

    def files(self, job: dict) -> list[tuple[str, str, str, float]]:
        inputs = Inputs.describe(job)
        return [self._file(k) for k in self._keys(inputs.base(), inputs.options.get('quality', 'fast'), inputs.op)]

    def preload(self) -> list[tuple[str, str, str, float]]:
        return [self._file(k) for k in self._keys(True, 'fast')]

    @classmethod
    def length(cls, seconds: float) -> int:
        """Frames at 24 fps on the model's 17k+5 grid (124 = about 5 s), as the templates compute it."""
        frames = max(5, round(seconds * cls.FPS))
        return frames + (5 - frames % 17) % 17

    @staticmethod
    def mentions(text: str) -> str:
        """@1, @v1, @s1 as Atelier writes them, as H3 reads them: <Picture 1>, <Video 1>, <Audio 1>."""
        text = re.sub(r'(?<![\w<])@v([1-9])\b', r'<Video \1>', text.strip())
        text = re.sub(r'(?<![\w<])@s([1-9])\b', r'<Audio \1>', text)
        return re.sub(r'(?<![\w<])@([1-9])\b', r'<Picture \1>', text)

    @classmethod
    def prompt(cls, text: str, inputs: Inputs, duration: float) -> str:
        """The person's prompt as H3 expects it. A prompt already in one of the official formats (the prompt helper
        writes them) goes as it is; otherwise the alignment line (first and last frames) or the reference fields are
        added around it, so every input is named."""
        text = cls.mentions(text)
        mark = f'{duration:.2f}'
        if inputs.base():
            if not inputs.pictures or re.search(r'aligns with the|is fully referenced|integrated_multimodal_description', text):
                return text
            ats = sorted(moment(p['at']) for p in inputs.pictures)
            if ats == [0.0]:
                line = 'For the target video, at 0.00 seconds into the target video, <Picture 1> (from [Shot 1]) is fully referenced.'
            elif ats == [math.inf]:
                line = f'How the reference pictures align with the target video — <Picture 1> (from [Shot 1]) aligns with the {mark}-second mark of the target video.'
            else:
                line = ('How the reference pictures align with the target video — Picture 1 (from Shot 1) aligns with the 0.00-second mark of the '
                        f'target video; Picture 2 (from Shot 1) aligns with the {mark}-second mark of the target video.')
            return f'{line}\n\n{text}'
        if 'subject_definitions' in text:
            return text
        lines, kinds = [], []
        for n, p in enumerate(inputs.ordered_pictures(), 1):
            if p['role'] == 'ref':
                lines.append(f'<Picture {n}> is a reference picture: its people, places and things appear in the target video as they are.')
                kinds.append('reference generation')
            elif p['at'] == 'end':
                lines.append(f'<Picture {n}> is the last frame of the target video, at the {mark}-second mark.')
            elif float(p['at'] or 0) == 0:
                lines.append(f'<Picture {n}> is the first frame of [Shot 1].')
            else:
                lines.append(f'<Picture {n}> is the keyframe at the {float(p["at"]):.2f}-second mark of the target video.')
            if p['role'] == 'key':
                kinds.append('keyframe completion')
        number = 0
        for v in inputs.videos:
            if v['role'] == 'source' and inputs.op not in ('continue', 'replace'):
                continue
            number += 1
            if v['role'] == 'ref':
                lines.append(f'<Video {number}> is a reference video: its movement, camera and style guide the target video.')
                kinds.append('reference generation')
            elif inputs.op == 'continue':
                lines.append(f'<Video {number}> is the video that the target video continues from its last frame.')
                kinds.append('video continuation')
            else:
                lines.append(f'<Video {number}> is the video being edited: {inputs.options.get("target", "")} is replaced, the rest stays as it is.')
                kinds.append('video editing')
        for n, a in enumerate(inputs.sounds, 1):
            if a['role'] == 'ref':
                lines.append(f'<Audio {n}> is a reference sound: the voices and sounds of the target video follow its timbre and style.')
                kinds.append('audio reference')
            else:
                lines.append(f'<Audio {n}> is the soundtrack of the target video from the {moment(a["at"]):.2f}-second mark, reused as it is.')
                kinds.append('audio reuse')
        if inputs.op in ('pose', 'depth', 'edges'):
            kinds.append('reference generation')
        if inputs.options.get('keep_audio'):
            kinds.append('audio reuse')
        order = ['video editing', 'video continuation', 'keyframe completion', 'reference generation', 'audio reuse', 'audio reference']
        kinds = sorted(set(kinds), key=order.index) or ['reference generation']
        first = re.split(r'(?<=[.!?])\s', text, maxsplit=1)[0]
        return (f'subject_definitions:\n' + '\n'.join(lines) + f'\n\nsummary:\n[{" + ".join(kinds)}] {first}\n\n'
                f'detailed_description:\n{text}')

    def stage(self, job: dict, inputs: Inputs, folder: str) -> dict:
        """The files the workflow reads, made in ComfyUI's input folder: the reference videos (24 fps, together up to
        15 s, with a sound track each), the sounds as WAV, the end of a video to continue, and the video to follow or edit
        at the request's size. Returns what graph() needs."""
        o = inputs.options
        megapixels = self.MEGAPIXELS.get(o.get('resolution', '768p'), 0.98)
        pictures = inputs.ordered_pictures()
        source = inputs.source
        keys = [p for p in pictures if p['role'] == 'key']
        if source:
            width, height = canvas(source['info']['width'], source['info']['height'], megapixels)
        elif keys:
            # The pinned pictures fill the whole frame, so the video takes the shape of the first of them.
            width, height = canvas(keys[0]['width'], keys[0]['height'], megapixels)
        else:
            width, height = canvas(*self.ASPECTS.get(o.get('aspect', '16:9'), (16, 9)), megapixels)
        length = self.length(float(o.get('seconds', 5)))
        if source and inputs.op != 'continue':
            # A video that follows or edits another is no longer than it: the frames it has, down to the model's grid.
            frames = int(source['info']['duration'] * self.FPS + 0.01)
            if frames < length:
                length = max(22, (frames - 5) // 17 * 17 + 5)
        duration = length / self.FPS
        prefix = f'atelier-{job["id"]}'
        staged: dict = {'width': width, 'height': height, 'length': length, 'base': inputs.base(), 'op': inputs.op,
                        'pictures': [(os.path.basename(p['path']), p['role'], p['at']) for p in pictures],
                        'videos': [], 'sounds': [], 'guide': None, 'control': None, 'target': o.get('target', '')}
        made: list[str] = []
        refs = [v for v in inputs.videos if v['role'] == 'ref']
        if source and inputs.op in ('continue', 'replace'):
            refs = [source] + refs
        for n, v in enumerate(refs):
            share = self.REFERENCE_SECONDS / len(refs)
            name = f'{prefix}-video{n}.mp4'
            start = max(0.0, v['info']['duration'] - share) if v is source and inputs.op == 'continue' else 0.0
            clip(v['path'], os.path.join(folder, name), start=start, duration=share, size=canvas(v['info']['width'], v['info']['height'], 0.4), silence=True)
            staged['videos'].append(name)
            made.append(name)
        share = self.REFERENCE_SECONDS / max(1, sum(1 for a in inputs.sounds if a['role'] == 'ref'))
        for n, a in enumerate(inputs.sounds):
            name = f'{prefix}-sound{n}.wav'
            audio_file(a['path'], os.path.join(folder, name), duration=share if a['role'] == 'ref' else max(0.5, duration - min(moment(a['at']), duration)))
            staged['sounds'].append((name, a['role'], a['at']))
            made.append(name)
        if source and inputs.op == 'continue':
            name = f'{prefix}-end.mp4'
            staged['guide'] = (name, tail(source['path'], os.path.join(folder, name), (width, height)))
            made.append(name)
        elif source:
            name = f'{prefix}-source.mp4'
            clip(source['path'], os.path.join(folder, name), duration=min(source['info']['duration'], duration), size=(width, height), sound=False)
            staged['control'] = name
            made.append(name)
        staged['made'] = made
        return staged

    def graph(self, job: dict, staged: dict, seed: int, prefix: str, inputs: Inputs) -> tuple[dict, str, dict]:
        """The ComfyUI workflow (API format) for a request whose files stage() made."""
        o = job['options']
        quality, op = o.get('quality', 'fast'), staged['op']
        base = staged['base']
        keys = self._keys(base, quality)
        width, height, length = staged['width'], staged['height'], staged['length']
        g: dict[str, dict] = {
            'unet': {'class_type': 'UNETLoader', 'inputs': {'unet_name': self.FILES[keys[0]][1], 'weight_dtype': 'default'}},
            'clip': {'class_type': 'CLIPLoader', 'inputs': {'clip_name': self.FILES['clip'][1], 'type': 'minimax', 'device': 'default'}},
            'vae': {'class_type': 'VAELoader', 'inputs': {'vae_name': self.FILES['vae'][1]}},
            'audio_vae': {'class_type': 'VAELoader', 'inputs': {'vae_name': self.FILES['audio_vae'][1]}},
        }
        model = ['unet', 0]
        if len(keys) > 4:
            g['lora'] = {'class_type': 'LoraLoaderModelOnly', 'inputs': {'model': model, 'lora_name': self.FILES[keys[4]][1], 'strength_model': 1.0}}
            model = ['lora', 0]
        for i, (name, _, _) in enumerate(staged['pictures']):
            g[f'picture{i}'] = {'class_type': 'LoadImage', 'inputs': {'image': name}}
        text = self.prompt(job['prompt'], inputs, length / self.FPS)

        if staged['control']:
            # The video to follow or edit, and the Fun ControlNet on the model: the movement as pose skeletons, depth or
            # edges, or the part to replace as a mask (SAM 3 finds it from its name, in every frame).
            g['source'] = {'class_type': 'LoadVideo', 'inputs': {'file': staged['control']}}
            g['source_parts'] = {'class_type': 'GetVideoComponents', 'inputs': {'video': ['source', 0]}}
            frames = ['source_parts', 0]
            control: dict = {'model': model, 'model_patch': ['patch', 0], 'vae': ['vae', 0], 'strength': 1.0, 'start_percent': 0.0, 'end_percent': 1.0}
            if op == 'edges':
                g['edges'] = {'class_type': 'Canny', 'inputs': {'image': frames, 'low_threshold': 0.4, 'high_threshold': 0.8}}
                control['control_video'] = ['edges', 0]
            elif op == 'depth':
                g['depth_model'] = {'class_type': 'LoadDA3Model', 'inputs': {'model_name': self.FILES['depth'][1], 'weight_dtype': 'default'}}
                g['depth_geometry'] = {'class_type': 'DA3Inference', 'inputs': {'da3_model': ['depth_model', 0], 'image': frames, 'resolution': 504,
                                                                                 'resize_method': 'lower_bound_resize', 'mode': 'mono'}}
                g['depth'] = {'class_type': 'DA3Render', 'inputs': {'da3_geometry': ['depth_geometry', 0], 'output': 'depth',
                                                                     'output.normalization': 'v2_style', 'output.apply_sky_clip': False}}
                control['control_video'] = ['depth', 0]
            elif op == 'pose':
                g['pose_model'] = {'class_type': 'CheckpointLoaderSimple', 'inputs': {'ckpt_name': self.FILES['sdpose'][1]}}
                g['detector'] = {'class_type': 'UNETLoader', 'inputs': {'unet_name': self.FILES['detector'][1], 'weight_dtype': 'default'}}
                g['pose_frames'] = {'class_type': 'ResizeImageMaskNode', 'inputs': {'input': frames, 'resize_type': 'scale longer dimension',
                                                                                     'resize_type.longer_size': 1024, 'scale_method': 'lanczos'}}
                g['people'] = {'class_type': 'RTDETR_detect', 'inputs': {'model': ['detector', 0], 'image': ['pose_frames', 0], 'threshold': 0.5,
                                                                         'class_name': 'person', 'max_detections': 4}}
                g['keypoints'] = {'class_type': 'SDPoseKeypointExtractor', 'inputs': {'model': ['pose_model', 0], 'vae': ['pose_model', 2],
                                                                                      'image': ['pose_frames', 0], 'batch_size': 16, 'bboxes': ['people', 0]}}
                g['pose'] = {'class_type': 'SDPoseDrawKeypoints', 'inputs': {'keypoints': ['keypoints', 0], 'draw_body': True, 'draw_hands': True,
                                                                             'draw_face': True, 'draw_feet': True, 'stick_width': 4, 'face_point_size': 2,
                                                                             'score_threshold': 0.5, 'draw_head': True}}
                control['control_video'] = ['pose', 0]
            else:
                g['sam'] = {'class_type': 'CheckpointLoaderSimple', 'inputs': {'ckpt_name': self.FILES['sam'][1]}}
                g['sam_text'] = {'class_type': 'CLIPTextEncode', 'inputs': {'text': staged['target'], 'clip': ['sam', 1]}}
                g['found'] = {'class_type': 'SAM3_Detect', 'inputs': {'model': ['sam', 0], 'image': frames, 'conditioning': ['sam_text', 0],
                                                                       'threshold': 0.5, 'refine_iterations': 2, 'individual_masks': False}}
                g['mask'] = {'class_type': 'GrowMask', 'inputs': {'mask': ['found', 0], 'expand': 12, 'tapered_corners': True}}
                control.update(mask=['mask', 0], source_video=frames)
            g['patch'] = {'class_type': 'ModelPatchLoader', 'inputs': {'name': self.FILES['control'][1]}}
            g['control'] = {'class_type': 'MiniMaxH3FunControlNetApply', 'inputs': control}
            model = ['control', 0]

        if base:
            inputs_ = {'clip': ['clip', 0], 'vae': ['vae', 0], 'prompt': text, 'width': width, 'height': height, 'length': length}
            for i, (_, _, at) in enumerate(staged['pictures']):
                inputs_['last_frame' if at == 'end' else 'first_frame'] = [f'picture{i}', 0]
            g['condition'] = {'class_type': 'MiniMaxH3ImageToVideo', 'inputs': inputs_}
        else:
            inputs_ = {'clip': ['clip', 0], 'vae': ['vae', 0], 'audio_vae': ['audio_vae', 0], 'prompt': text, 'width': width,
                       'height': height, 'length': length, 'ref_image_size': 'match'}
            for i in range(len(staged['pictures'])):
                inputs_[f'ref_images.ref_image_{i}'] = [f'picture{i}', 0]
            for i, name in enumerate(staged['videos']):
                g[f'video{i}'] = {'class_type': 'LoadVideo', 'inputs': {'file': name}}
                g[f'video{i}_parts'] = {'class_type': 'GetVideoComponents', 'inputs': {'video': [f'video{i}', 0]}}
                inputs_[f'ref_videos.ref_video_{i}'] = [f'video{i}_parts', 0]
                inputs_[f'ref_video_audios.ref_video_audio_{i}'] = [f'video{i}_parts', 1]
            for i, (name, _, _) in enumerate(staged['sounds']):
                g[f'sound{i}'] = {'class_type': 'LoadAudio', 'inputs': {'audio': name}}
                inputs_[f'ref_audios.ref_audio_{i}'] = [f'sound{i}', 0]
            g['condition'] = {'class_type': 'MiniMaxH3ReferenceToVideo', 'inputs': inputs_}

        # What is pinned at a moment: the end of the video to continue (with its sound), pictures, soundtracks.
        positive = ['condition', 0]
        guides: list[tuple[str, dict]] = []
        if staged['guide']:
            name, audio = staged['guide']
            g['guide_clip'] = {'class_type': 'LoadVideo', 'inputs': {'file': name}}
            g['guide_parts'] = {'class_type': 'GetVideoComponents', 'inputs': {'video': ['guide_clip', 0]}}
            guides.append(('guide', {'image': ['guide_parts', 0], **({'audio': ['guide_parts', 1]} if audio else {}), 'frame_idx': 0}))
        if not base:
            for i, (_, role, at) in enumerate(staged['pictures']):
                if role == 'key':
                    guides.append((f'pin{i}', {'image': [f'picture{i}', 0], 'frame_idx': self.frame(at, length)}))
            for i, (_, role, at) in enumerate(staged['sounds']):
                if role == 'key':
                    guides.append((f'pin_sound{i}', {'audio': [f'sound{i}', 0], 'frame_idx': self.frame(at, length)}))
        for name, guide in guides:
            g[name] = {'class_type': 'MiniMaxH3AddGuide', 'inputs': {'positive': positive, 'latent': ['condition', 1], 'vae': ['vae', 0],
                                                                    'audio_vae': ['audio_vae', 0], **guide}}
            positive = [name, 0]

        g['guider'] = {'class_type': 'BasicGuider', 'inputs': {'model': model, 'conditioning': positive}}
        g['noise'] = {'class_type': 'RandomNoise', 'inputs': {'noise_seed': seed}}
        if quality == 'fast':
            g['sampler'] = {'class_type': 'KSamplerSelect', 'inputs': {'sampler_name': 'lcm'}}
            g['sigmas'] = {'class_type': 'ManualSigmas', 'inputs': {'sigmas': self.FLEX_SIGMAS}}
        else:
            steps = 20 if quality == 'max' else (8 if base else 4)
            g['sampler'] = {'class_type': 'KSamplerSelect', 'inputs': {'sampler_name': 'res_multistep'}}
            g['sigmas'] = {'class_type': 'BasicScheduler', 'inputs': {'model': model, 'scheduler': 'simple', 'steps': steps, 'denoise': 1.0}}
        g['sample'] = {'class_type': 'SamplerCustomAdvanced', 'inputs': {'noise': ['noise', 0], 'guider': ['guider', 0], 'sampler': ['sampler', 0],
                                                                       'sigmas': ['sigmas', 0], 'latent_image': ['condition', 1]}}
        g['decode'] = {'class_type': 'VAEDecode', 'inputs': {'samples': ['sample', 0], 'vae': ['vae', 0]}}
        g['decode_audio'] = {'class_type': 'VAEDecodeAudio', 'inputs': {'samples': ['sample', 0], 'vae': ['audio_vae', 0]}}
        g['video'] = {'class_type': 'CreateVideo', 'inputs': {'images': ['decode', 0], 'audio': ['decode_audio', 0], 'fps': float(self.FPS)}}
        g['save'] = {'class_type': 'SaveVideo', 'inputs': {'video': ['video', 0], 'filename_prefix': prefix, 'format': 'auto', 'format.codec': 'auto'}}
        return g, 'save', {'width': width, 'height': height, 'length': length}

    @classmethod
    def frame(cls, at, length: int) -> int:
        """The frame of a moment (seconds, or 'end': the last frame)."""
        return -1 if at == 'end' else min(length - 1, max(0, round(float(at or 0) * cls.FPS)))

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        comfy = worker.comfy
        folder = comfy.input_dir()
        inputs = Inputs.fetch(worker, job, folder, report)
        staged = None
        try:
            if inputs.videos:
                report('preparing', message='Preparing the videos')
            staged = self.stage(job, inputs, folder)
            seed = job['options'].get('seed')
            seed = seed if isinstance(seed, int) else random.randint(0, 2 ** 53)
            graph, output, _ = self.graph(job, staged, seed, f'atelier/{job["id"]}', inputs)
            path = comfy.run(graph, output, report, cancelled)
            return finish(worker, inputs, path, job), {'seed': seed}
        finally:
            inputs.clean()
            for name in (staged or {}).get('made', []):
                try:
                    os.remove(os.path.join(folder, name))
                except OSError:
                    pass


def finish(worker: 'Worker', inputs: Inputs, path: str, job: dict) -> str:
    """What comes after the model: a continuation joined to the video it continues, or the sound of the source kept."""
    source = inputs.source
    o = inputs.options
    if source is None:
        return path
    target = os.path.join(worker.workdir, f'final-{job["id"]}.mp4')
    if inputs.op == 'continue' and o.get('join', True):
        join(source['path'], path, target)
    elif inputs.op != 'continue' and o.get('keep_audio') and with_sound_of(path, source['path'], target):
        pass
    else:
        return path
    os.remove(path)
    return target


class Fake(Engine):
    """A stand-in that makes a test pattern with ffmpeg, for checking the worker and Atelier without a GPU. It fetches
    the request's inputs and joins or keeps sound as H3 would, so those paths are checked too."""
    id = 'h3'
    label = 'Test pattern'

    def __init__(self, steps: int = 4, pause: float = 0.4):
        self.steps = steps
        self.pause = pause

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        o = job['options']
        if 'fail' in job['prompt']:
            raise RuntimeError('The test asked this request to fail.')
        inputs = Inputs.fetch(worker, job, os.path.join(worker.workdir, 'inputs'), report)
        try:
            report('loading')
            for step in range(1, self.steps + 1):
                time.sleep(self.pause)
                if cancelled():
                    raise Cancelled()
                report('generating', step, self.steps)
            keys = [p for p in inputs.ordered_pictures() if p['role'] == 'key']
            shape = ((inputs.source['info']['width'], inputs.source['info']['height']) if inputs.source
                     else (keys[0]['width'], keys[0]['height']) if keys else H3.ASPECTS.get(o.get('aspect', '16:9'), (16, 9)))
            width, height = canvas(*shape, 0.05)
            seconds = H3.length(float(o.get('seconds', 5))) / H3.FPS
            path = os.path.join(worker.workdir, f'fake-{job["id"]}.mp4')
            sh(['ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', f'testsrc2=size={width}x{height}:rate=24', '-f', 'lavfi', '-i',
                'sine=frequency=440:sample_rate=48000', '-t', f'{seconds:.3f}', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac',
                '-shortest', path], timeout=120)
            path = finish(worker, inputs, path, job)
        finally:
            inputs.clean()
        seed = o.get('seed') if isinstance(o.get('seed'), int) else 1234
        return path, {'seed': seed}


# Pictures --------------------------------------------------------------------------------------------------------------

def pillow():
    """Pillow, which comes with Colab and with ComfyUI's packages."""
    from PIL import Image, ImageFilter, ImageOps
    Image.MAX_IMAGE_PIXELS = 400_000_000
    return Image, ImageFilter, ImageOps


def ratio(width: int, height: int) -> str:
    """A width and height as their lowest whole ratio, W:H."""
    g = math.gcd(int(width), int(height)) or 1
    return f'{int(width) // g}:{int(height) // g}'


def parse_ratio(value) -> tuple[int, int] | None:
    """W:H (or WxH) as two numbers, when it is a sensible shape for a picture."""
    match = re.match(r'^\s*(\d{1,5})\s*[:x×]\s*(\d{1,5})\s*$', str(value or ''))
    if not match or not int(match[1]) or not int(match[2]) or not 0.2 <= int(match[1]) / int(match[2]) <= 5:
        return None
    return int(match[1]), int(match[2])


def expanded(text: str) -> tuple[str, tuple[int, int] | None]:
    """The caption and the shape in the prompt expander's answer: one JSON object, after its thinking."""
    text = re.sub(r'(?s)<think>.*?</think>', '', text or '').strip()
    start, end = text.find('{'), text.rfind('}')
    data = None
    if 0 <= start < end:
        try:
            data = json.loads(text[start:end + 1])
        except ValueError:
            data = None
    if isinstance(data, dict):
        caption = data.get('expanded_caption')
        shape = data.get('target_aspect_ratio') or data.get('aspect_ratio')
    else:
        # A caption with a quotation mark left unescaped: read it up to the key that follows it.
        match = re.search(r'"expanded_caption"\s*:\s*"(.*)"\s*,\s*"(?:target_)?aspect_ratio"\s*:\s*"([^"]*)"', text, re.S)
        if not match:
            match = re.search(r'"(?:target_)?aspect_ratio"\s*:\s*"([^"]*)"\s*,\s*"expanded_caption"\s*:\s*"(.*)"\s*}', text, re.S)
            caption, shape = (match[2], match[1]) if match else (None, None)
        else:
            caption, shape = match[1], match[2]
        if isinstance(caption, str):
            caption = caption.replace('\\"', '"').replace('\\n', ' ').replace('\\\\', '\\')
    if not isinstance(caption, str) or not caption.strip():
        raise ValueError('the prompt expander did not answer with a caption')
    return re.sub(r'\s+', ' ', caption).strip(), parse_ratio(shape)


def safetensors_ok(path: str) -> bool:
    """Whether a file is a .safetensors one (and not, say, a sign-in page saved in its place)."""
    try:
        with open(path, 'rb') as f:
            length = int.from_bytes(f.read(8), 'little')
            if not 2 <= length <= 100_000_000 or length + 8 > os.path.getsize(path):
                return False
            return isinstance(json.loads(f.read(length)), dict)
    except (OSError, ValueError):
        return False


class Pictures:
    """The pictures of a picture request, as ComfyUI gets them: the ones it sends, in order (<Picture 1>… ; the first is the
    one being changed), and for a marked area the copy that marks it, last. original and change keep the first picture and
    the area (255 where it changes) at its own size, to paste the result back only there."""

    MAGENTA = (255, 0, 255)

    def __init__(self, folder: str, job: str):
        self.folder = folder
        self.job = job
        self.names: list[str] = []
        self.sizes: list[tuple[int, int]] = []
        self.planner: list[str] = []
        self.original = None
        self.change = None
        self.files: list[str] = []

    def _save(self, image, name: str) -> str:
        path = os.path.join(self.folder, name)
        image.save(path, 'PNG', compress_level=1)
        self.files.append(path)
        return name

    @staticmethod
    def flat(image, color: tuple[int, int, int]):
        """The picture without transparency: what was transparent becomes color."""
        Image, _, _ = pillow()
        if image.mode in ('RGBA', 'LA', 'PA') or (image.mode == 'P' and 'transparency' in image.info):
            rgba = image.convert('RGBA')
            out = Image.new('RGB', rgba.size, color)
            out.paste(rgba, mask=rgba.getchannel('A'))
            return out
        return image.convert('RGB')

    @staticmethod
    def fit(image, megapixels: float):
        """The picture at most this many megapixels (the model reads its pictures at 1 to 2K anyway)."""
        Image, _, _ = pillow()
        area = image.width * image.height
        if area <= megapixels * 1048576:
            return image
        scale = math.sqrt(megapixels * 1048576 / area)
        return image.resize((max(1, round(image.width * scale)), max(1, round(image.height * scale))), Image.LANCZOS)

    @classmethod
    def fetch(cls, worker: 'Worker', job: dict, folder: str, report, planner: bool) -> 'Pictures':
        Image, _, ImageOps = pillow()
        pictures = cls(folder, job['id'])
        os.makedirs(folder, exist_ok=True)
        count = int(job.get('images') or 0)
        marked = bool(job.get('mask')) and count > 0
        total = count + (1 if marked else 0)
        for n in range(count):
            report('preparing', n, total)
            data = worker.api.fetch('input', {'job': job['id'], 'index': n})
            image = Image.open(io.BytesIO(data))
            image.load()
            image = ImageOps.exif_transpose(image)
            # The picture being changed, where an area is marked: what is transparent (the empty canvas of Expandir) is gray.
            image = cls.flat(image, (128, 128, 128) if marked and n == 0 else (255, 255, 255))
            if n == 0 and marked:
                pictures.original = image
            sent = cls.fit(image, H3Image.MAX_INPUT_MEGAPIXELS)
            pictures.names.append(pictures._save(sent, f'atelier-{job["id"]}-{n}.png'))
            pictures.sizes.append(image.size)
        if marked:
            report('preparing', count, total)
            mask = Image.open(io.BytesIO(worker.api.fetch('input', {'job': job['id'], 'index': 'mask'})))
            mask.load()
            alpha = mask.convert('RGBA').getchannel('A').resize(pictures.original.size, Image.BILINEAR)
            # The mask is transparent where the picture changes (as for the image APIs).
            pictures.change = alpha.point(lambda a: 255 if a < 128 else 0)
            if pictures.change.getbbox() is None:
                raise ValueError('The marked area is empty: paint the area to change.')
            original = cls.fit(pictures.original, 4)
            change = pictures.change.resize(original.size, Image.NEAREST)
            painted = Image.blend(original, Image.new('RGB', original.size, cls.MAGENTA), 0.8)
            pictures.names.append(pictures._save(Image.composite(painted, original, change), f'atelier-{job["id"]}-mark.png'))
            pictures.sizes.append(pictures.original.size)
        if planner:
            # The prompt expander sees the same pictures, smaller.
            for n, name in enumerate(pictures.names):
                with Image.open(os.path.join(folder, name)) as image:
                    pictures.planner.append(pictures._save(cls.fit(image.convert('RGB'), 1), f'atelier-{job["id"]}-plan-{n}.png'))
        return pictures

    def clean(self) -> None:
        for path in self.files:
            try:
                os.remove(path)
            except OSError:
                pass


class H3Image(Engine):
    """MiniMax H3-Image in ComfyUI, from the official templates (image_minimax_h3_image_t2i and _edit): the int8 model, 6
    steps of euler at CFG 1 with the negative zeroed out, the pictures as <Picture 1>, <Picture 2>… (the first is the one
    being changed). Planejar is the templates' prompt expander (Qwen3.5 9B), run as a step of its own before the picture.
    An area (the brush, Expandir) goes as a copy with the area painted magenta, and the result is pasted into the original
    only there. The account's LoRAs load on the model at their strengths, their trigger words added to the prompt."""
    id = 'h3-image'
    label = 'MiniMax H3-Image'
    kind = 'image'
    min_mb = MIN_GPU_MB
    comfy = True
    HF = 'https://huggingface.co/Comfy-Org/'
    FILES = {
        'model': ('diffusion_models', 'minimax_h3_image_pruned_int8_convrot.safetensors', HF + 'MiniMax-H3-Image/resolve/main/diffusion_models/', 21.0),
        'clip': ('text_encoders', 'qwen3vl_32b_minimax_h3_int8_convrot.safetensors', HF + 'MiniMax-H3/resolve/main/text_encoders/', 25.3),
        'vae': ('vae', 'minimax_h3_image_vae_fp16.safetensors', HF + 'MiniMax-H3-Image/resolve/main/vae/', 1.2),
        'planner': ('text_encoders', 'qwen3.5_9b_w4a8_gptq.safetensors', HF + 'Qwen3.5/resolve/main/text_encoders/', 6.9),
    }
    STEPS = 6
    # Pictures above this are made smaller before they go to the model, which reads them at 1 to 2K anyway.
    MAX_INPUT_MEGAPIXELS = 16
    MAX_MEGAPIXELS = 20
    # The prompt expander's instructions, as ComfyUI's official templates have them (comfyui-workflow-templates-json).
    TEMPLATES = {'t2i': 'image_minimax_h3_image_t2i.json', 'edit': 'image_minimax_h3_image_edit.json'}
    _instructions: dict[str, tuple[str, str]] = {}

    def _file(self, key: str) -> tuple[str, str, str, float]:
        folder, name, base, size = self.FILES[key]
        return folder, name, base + name, size

    @staticmethod
    def lora_file(lora: dict) -> tuple[str, str, str, float]:
        """Where a LoRA of the account's list goes: named by its id and link, so a link changed in Atelier downloads again."""
        url = str(lora.get('url') or '')
        tag = hashlib.sha1(url.encode()).hexdigest()[:8]
        return 'loras', f'atelier_{re.sub(r"[^a-f0-9]", "", str(lora.get("id") or ""))[:16]}_{tag}.safetensors', url, 0.3

    @staticmethod
    def plans(job: dict) -> bool:
        return (job.get('options') or {}).get('thinking', 'off') != 'off'

    def files(self, job: dict) -> list[tuple[str, str, str, float]]:
        keys = ['model', 'clip', 'vae'] + (['planner'] if self.plans(job) else [])
        return [self._file(k) for k in keys] + [self.lora_file(l) for l in (job.get('options') or {}).get('loras') or []]

    def preload(self) -> list[tuple[str, str, str, float]]:
        return [self._file(k) for k in ('model', 'clip', 'vae')]

    # The prompt ---------------------------------------------------------------------------------------------------------

    @classmethod
    def instructions(cls, kind: str) -> tuple[str, str]:
        """The expander's system prompt and task (with {input text} where the request goes), read from the templates."""
        if kind not in cls._instructions:
            import importlib.resources
            import comfyui_workflow_templates_json
            path = importlib.resources.files(comfyui_workflow_templates_json) / 'templates' / cls.TEMPLATES[kind]
            data = json.loads(path.read_text(encoding='utf-8'))
            nodes = list(data.get('nodes') or [])
            for graph in (data.get('definitions') or {}).get('subgraphs') or []:
                nodes += graph.get('nodes') or []
            texts = {n.get('title'): (n.get('widgets_values') or [''])[0] for n in nodes if n.get('type') == 'PrimitiveStringMultiline'}
            system, task = texts.get('Text (system_prompt)'), texts.get('Text (task_prompt)')
            if not isinstance(system, str) or not isinstance(task, str) or '{input text}' not in task:
                raise RuntimeError(f'The prompt expander\'s instructions are not in {cls.TEMPLATES[kind]}.')
            cls._instructions[kind] = (system, task)
        return cls._instructions[kind]

    @staticmethod
    def wanted_size(job: dict) -> tuple[int, int] | None:
        match = re.match(r'^(\d+)x(\d+)$', str((job.get('options') or {}).get('size') or ''))
        return (int(match[1]), int(match[2])) if match and int(match[1]) and int(match[2]) else None

    def plan_input(self, job: dict, pictures: Pictures) -> tuple[str, str]:
        """Which expander (t2i or edit) and what it reads: the request as typed, the pictures' shapes and the one asked for."""
        typed = (job.get('plan') or {}).get('typed') or job['prompt']
        size = self.wanted_size(job)
        if not pictures.names:
            return 't2i', typed + (f'\n\nThe final image is {size[0]}x{size[1]} pixels.' if size else '')
        lines = [f'Reference Media: <Picture {n + 1}> aspect_ratio {ratio(*s)}' for n, s in enumerate(pictures.sizes)]
        lines.append('User Editing Instruction: ' + json.dumps(typed, ensure_ascii=False))
        lines.append('User Aspect Ratio Selection: ' + (ratio(*size) if size else 'adaptive'))
        return 'edit', '\n'.join(lines)

    def plan(self, comfy: 'Comfy', job: dict, pictures: Pictures, report, cancelled) -> tuple[str, tuple[int, int] | None]:
        """The expander's caption, and the shape it chose for the picture."""
        kind, text = self.plan_input(job, pictures)
        system, task = self.instructions(kind)
        seed = random.randint(0, 2 ** 53)
        g: dict[str, dict] = {'planner': {'class_type': 'CLIPLoader', 'inputs': {'clip_name': self.FILES['planner'][1], 'type': 'minimax', 'device': 'default'}}}
        generate = {'clip': ['planner', 0], 'prompt': task.replace('{input text}', text), 'system_prompt': system, 'max_length': 8192,
                    'sampling_mode': 'on', 'sampling_mode.temperature': 1.0, 'sampling_mode.top_k': 20, 'sampling_mode.top_p': 0.95,
                    'sampling_mode.min_p': 0.0, 'sampling_mode.repetition_penalty': 1.0, 'sampling_mode.seed': seed,
                    'sampling_mode.presence_penalty': 0.0, 'thinking': True, 'use_default_template': True, 'mtp': 'auto'}
        for n, name in enumerate(pictures.planner):
            g[f'plan_picture{n}'] = {'class_type': 'LoadImage', 'inputs': {'image': name}}
            generate[f'images.image{n + 1}'] = [f'plan_picture{n}', 0]
        g['plan'] = {'class_type': 'TextGenerateV2', 'inputs': generate}
        g['plan_text'] = {'class_type': 'PreviewAny', 'inputs': {'source': ['plan', 0]}}
        return expanded(comfy.run(g, 'plan_text', report, cancelled, what='prompt', timeout=15 * 60))

    @staticmethod
    def final_prompt(job: dict, caption: str | None) -> str:
        """What the model reads: the expander's caption between what Atelier adds (or the prompt as Atelier sent it), with
        the trigger words of the LoRAs that are not in it yet."""
        plan = job.get('plan') or {}
        prompt = (plan.get('before', '') + caption + plan.get('after', '')) if caption else job['prompt']
        words = []
        for lora in (job.get('options') or {}).get('loras') or []:
            for word in re.split(r'\s*,\s*', str(lora.get('trigger') or '').strip()):
                if word and word.lower() not in prompt.lower() and word not in words:
                    words.append(word)
        return (', '.join(words) + '\n\n' + prompt) if words else prompt

    # The picture --------------------------------------------------------------------------------------------------------

    def canvas(self, job: dict, pictures: Pictures, shape: tuple[int, int] | None) -> tuple[int, int]:
        """The size the model draws at: the megapixels of the quality (or of the size asked for, when it is bigger), in the
        shape of the size asked for, of the picture being changed, or the one the expander chose."""
        o = job.get('options') or {}
        megapixels = min(self.MAX_MEGAPIXELS, max(1.0, float(o.get('megapixels') or 16)))
        size = self.wanted_size(job)
        operation = job.get('operation') or 'generate'
        if pictures.change is not None:
            # The result goes back at the original's size: more than that (or than the 4 MP the model needs) is not seen.
            form = pictures.original.size
            megapixels = min(megapixels, max(4.0, form[0] * form[1] / 1048576))
        elif size:
            form = size
        elif shape:
            form = shape
        elif pictures.sizes and operation != 'generate':
            form = pictures.sizes[0]
        else:
            form = (1, 1)
        return canvas(*form, megapixels)

    def graph(self, job: dict, pictures: Pictures, prompt: str, width: int, height: int, seed: int) -> tuple[dict, str]:
        g: dict[str, dict] = {
            'unet': {'class_type': 'UNETLoader', 'inputs': {'unet_name': self.FILES['model'][1], 'weight_dtype': 'default'}},
            'clip': {'class_type': 'CLIPLoader', 'inputs': {'clip_name': self.FILES['clip'][1], 'type': 'minimax', 'device': 'default'}},
            'vae': {'class_type': 'VAELoader', 'inputs': {'vae_name': self.FILES['vae'][1]}},
        }
        model = ['unet', 0]
        for n, lora in enumerate((job.get('options') or {}).get('loras') or []):
            g[f'lora{n}'] = {'class_type': 'LoraLoaderModelOnly', 'inputs': {'model': model, 'lora_name': self.lora_file(lora)[1],
                                                                             'strength_model': float(lora.get('strength', 1.0))}}
            model = [f'lora{n}', 0]
        condition = {'clip': ['clip', 0], 'vae': ['vae', 0], 'prompt': prompt, 'width': width, 'height': height}
        for n, name in enumerate(pictures.names):
            g[f'picture{n}'] = {'class_type': 'LoadImage', 'inputs': {'image': name}}
            condition[f'images.image_{n}'] = [f'picture{n}', 0]
        g['condition'] = {'class_type': 'MiniMaxH3ImageConditioning', 'inputs': condition}
        g['negative'] = {'class_type': 'ConditioningZeroOut', 'inputs': {'conditioning': ['condition', 0]}}
        g['sampler'] = {'class_type': 'KSampler', 'inputs': {'model': model, 'seed': seed, 'steps': self.STEPS, 'cfg': 1.0, 'sampler_name': 'euler',
                                                             'scheduler': 'simple', 'positive': ['condition', 0], 'negative': ['negative', 0],
                                                             'latent_image': ['condition', 1], 'denoise': 1.0}}
        g['decode'] = {'class_type': 'VAEDecode', 'inputs': {'samples': ['sampler', 0], 'vae': ['vae', 0]}}
        g['save'] = {'class_type': 'SaveImage', 'inputs': {'images': ['decode', 0], 'filename_prefix': f'atelier/{job["id"]}'}}
        return g, 'save'

    @staticmethod
    def finish(worker: 'Worker', job: dict, pictures: Pictures, made) -> str:
        """The picture as Atelier gets it: pasted into the original only inside the marked area, at the size asked for an
        upscale, in the format of the request."""
        Image, ImageFilter, _ = pillow()
        made = made.convert('RGB')
        if pictures.change is not None:
            original = pictures.original
            made = made.resize(original.size, Image.LANCZOS)
            # A soft edge a little outside the area, so the seam does not show.
            edge = max(2, round(min(original.size) * 0.004))
            change = pictures.change.filter(ImageFilter.MaxFilter(2 * min(edge, 7) + 1)).filter(ImageFilter.GaussianBlur(edge))
            made = Image.composite(made, original, change)
        elif (job.get('operation') == 'upscale') and (size := H3Image.wanted_size(job)) and made.size != size:
            made = made.resize(size, Image.LANCZOS)
        o = job.get('options') or {}
        form = o.get('format') if o.get('format') in ('png', 'jpeg', 'webp') else 'png'
        quality = max(1, min(100, int(o.get('compression') or 90)))
        path = os.path.join(worker.workdir, f'picture-{job["id"]}.{"jpg" if form == "jpeg" else form}')
        if form == 'png':
            made.save(path, 'PNG', compress_level=6)
        elif form == 'jpeg':
            made.save(path, 'JPEG', quality=quality, subsampling=0 if quality >= 90 else 2, optimize=True)
        else:
            made.save(path, 'WEBP', quality=quality, method=4)
        return path

    def draw(self, worker: 'Worker', job: dict, pictures: Pictures, prompt: str, width: int, height: int, seed: int, report, cancelled):
        """The picture from the model, as Pillow opens it."""
        Image, _, _ = pillow()
        graph, output = self.graph(job, pictures, prompt, width, height, seed)
        path = worker.comfy.run(graph, output, report, cancelled, what='picture')
        try:
            with Image.open(path) as image:
                image.load()
                return image.copy()
        finally:
            try:
                os.remove(path)
            except OSError:
                pass

    def expand(self, worker: 'Worker', job: dict, pictures: Pictures, report, cancelled) -> tuple[str, tuple[int, int] | None]:
        return self.plan(worker.comfy, job, pictures, report, cancelled)

    def folder(self, worker: 'Worker') -> str:
        return worker.comfy.input_dir()

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        for lora in (job.get('options') or {}).get('loras') or []:
            folder, name, _, _ = self.lora_file(lora)
            path = os.path.join(worker.downloads.models, folder, name) if worker.downloads else ''
            if path and os.path.isfile(path) and not safetensors_ok(path):
                os.remove(path)
                raise RuntimeError(f'The link of the LoRA "{lora.get("name") or name}" did not give a .safetensors file. Check it in '
                                   'Settings › GPU; on Civitai, a LoRA that asks you to sign in needs a CIVITAI_TOKEN secret in Colab.')
        planner = self.plans(job)
        pictures = Pictures.fetch(worker, job, self.folder(worker), report, planner)
        try:
            caption, shape = None, None
            if planner:
                report('planning')
                try:
                    caption, shape = self.expand(worker, job, pictures, report, cancelled)
                except Cancelled:
                    raise
                except Exception as error:
                    log(f'The prompt expander failed ({error}); making the picture from the prompt as written.')
            width, height = self.canvas(job, pictures, shape)
            seed = (job.get('options') or {}).get('seed')
            seed = seed if isinstance(seed, int) and seed >= 0 else random.randint(0, 2 ** 53)
            made = self.draw(worker, job, pictures, self.final_prompt(job, caption), width, height, seed, report, cancelled)
            if cancelled():
                raise Cancelled()
            report('finishing')
            path = self.finish(worker, job, pictures, made)
            with pillow()[0].open(path) as image:
                size = image.size
            return path, {'seed': seed, 'planned_prompt': caption or '', 'width': size[0], 'height': size[1]}
        finally:
            pictures.clean()


class FakeImage(H3Image):
    """A stand-in for H3-Image that paints a test pattern with Pillow, for checking the worker and Atelier without a GPU.
    Everything else is as H3-Image does it: the pictures fetched, the expander's caption (a fake one), the size, the area
    pasted into the original and the format."""
    min_mb = 0
    comfy = False

    def __init__(self, steps: int = 3, pause: float = 0.3):
        self.steps = steps
        self.pause = pause
        self.prompts: list[str] = []

    def files(self, job: dict) -> list[tuple[str, str, str, float]]:
        return []

    def preload(self) -> list[tuple[str, str, str, float]]:
        return []

    def folder(self, worker: 'Worker') -> str:
        return os.path.join(worker.workdir, 'inputs')

    def expand(self, worker: 'Worker', job: dict, pictures: Pictures, report, cancelled) -> tuple[str, tuple[int, int] | None]:
        kind, text = self.plan_input(job, pictures)
        if 'plan-fail' in job['prompt']:
            raise RuntimeError('The test asked the expander to fail.')
        return f'Expanded ({kind}): ' + text.replace('\n', ' '), (16, 9) if kind == 't2i' else None

    def draw(self, worker: 'Worker', job: dict, pictures: Pictures, prompt: str, width: int, height: int, seed: int, report, cancelled):
        Image, _, _ = pillow()
        if 'fail' in job['prompt'] and 'plan-fail' not in job['prompt']:
            raise RuntimeError('The test asked this request to fail.')
        report('loading')
        for step in range(1, self.steps + 1):
            time.sleep(self.pause)
            if cancelled():
                raise Cancelled()
            report('generating', step, self.steps)
        self.prompts.append(prompt)
        # Small, in the shape the model would draw: the size comes from the shape.
        width, height = canvas(width, height, 0.25)
        image = Image.linear_gradient('L').resize((width, height)).convert('RGB')
        tint = Image.new('RGB', (width, height), ((seed * 37) % 256, (seed * 91) % 256, (seed * 53) % 256))
        return Image.blend(image, tint, 0.5)


# Sounds ----------------------------------------------------------------------------------------------------------------
#
# Voices and songs (Atelier's Audio tab). Atelier sends a request's text, lyrics and description already in the form its
# model reads (Audio::prepare and Music::prepare, in options['prepared']). The songs run in ComfyUI, from its official
# templates (comfyui-workflow-templates: audio_ace_step_1_5_split, audio_ace_step1_5_xl_turbo, audio_yue2_text2music,
# audio_yue2_music_cover, audio_minimax_music_3, audio_stable_audio_3_medium). The voices, which ComfyUI does not run,
# each run in a Python environment of their own with the model's own package or server, on 127.0.0.1 inside the runtime
# like ComfyUI, so nothing is exposed. They follow each model's documentation; they have not run on a real GPU yet.

SOUND_CODECS = {'mp3': ['-c:a', 'libmp3lame', '-q:a', '0'], 'flac': ['-c:a', 'flac', '-compression_level', '8'], 'wav': ['-c:a', 'pcm_s16le']}
# The GPUs by the least memory a model needs (MB), as Atelier's Audio::engines names them.
GPU_NAMES = ((14000, 'T4'), (20000, 'L4'), (38000, 'A100'), (70000, 'A100 80 GB or G4'))
# The memory left beside a model under which the others leave the GPU before it runs (MB).
ROOM_MB = 30000


def sound_probe(path: str) -> dict:
    """What Atelier keeps about a sound: its duration, sample rate and channels (ffprobe)."""
    data = json.loads(sh(['ffprobe', '-v', 'error', '-print_format', 'json', '-show_streams', '-show_format', path], timeout=120))
    audio = next((s for s in data.get('streams', []) if s.get('codec_type') == 'audio'), None)
    if audio is None:
        raise RuntimeError('The model made no sound.')
    duration = float(audio.get('duration') or data.get('format', {}).get('duration') or 0)
    if duration <= 0:
        raise RuntimeError('The model made an empty sound.')
    return {'duration': round(duration, 3), 'sample_rate': int(audio.get('sample_rate') or 0), 'channels': int(audio.get('channels') or 0)}


def export_sound(source: str, fmt: str, base: str) -> str:
    """The sound in the format asked for (MP3 at V0, FLAC or 16-bit WAV), with its own sample rate and channels."""
    fmt = fmt if fmt in SOUND_CODECS else 'mp3'
    target = f'{base}.{fmt}'
    ffmpeg(['-i', source, '-vn', '-map', '0:a:0', *SOUND_CODECS[fmt], target])
    return target


def hsl(hue: float, saturation: float, lightness: float) -> str:
    """A colour as ffmpeg writes it (0xRRGGBB), from a hue in degrees."""
    import colorsys
    r, g, b = colorsys.hls_to_rgb(hue / 360 % 1, lightness, saturation)
    return '0x%02x%02x%02x' % (round(r * 255), round(g * 255), round(b * 255))


def waveform(path: str, workdir: str, key: str = '') -> str:
    """A picture of the sound's wave as a JPEG data URL: the track's cover until one is chosen or drawn ('' if ffmpeg
    can't draw it: Atelier then makes a plain one). Its colours come from key (the request), in the palette of the
    covers Atelier draws itself (Vault::plainCover): a dark background and the wave lighter, in neighbouring hues."""
    target = os.path.join(workdir, f'wave-{uuid.uuid4().hex}.jpg')
    hue = hashlib.sha256(key.encode()).digest()[0] / 255 * 360
    graph = (f'color=c={hsl(hue, .45, .2)}:s=1200x1200:d=1[bg];[0:a]aformat=channel_layouts=mono,'
             f'showwavespic=s=1080x440:colors={hsl(hue + 20, .7, .72)}:scale=sqrt[w];[bg][w]overlay=60:380,format=yuvj420p')
    try:
        ffmpeg(['-i', path, '-filter_complex', graph, '-frames:v', '1', '-q:v', '3', target], timeout=300)
        with open(target, 'rb') as f:
            return 'data:image/jpeg;base64,' + base64.b64encode(f.read()).decode()
    except Exception as error:
        log(f'No waveform for the cover ({error}).')
        return ''
    finally:
        if os.path.exists(target):
            os.remove(target)


def peak_db(path: str) -> float | None:
    """The loudest sample of a sound in dBFS (ffmpeg's volumedetect)."""
    text = sh(['ffmpeg', '-hide_banner', '-nostats', '-i', path, '-af', 'volumedetect', '-f', 'null', '-'], timeout=600, check=False)
    match = re.search(r'max_volume:\s*(-?[\d.]+|-inf) dB', text)
    return None if not match or match[1] == '-inf' else float(match[1])


def edit_sound(source: str, target: str, edit: dict, info: dict) -> None:
    """A track cut, faded and at another volume, as Atelier's createAudioEdit asked: cut keep (only start to end) or
    remove (start to end taken out), fade_in and fade_out in seconds, gain_db, or normalize (the loudest peak just
    under full scale, so it is as loud as it can be without distorting)."""
    duration = info['duration']
    start = min(max(float(edit.get('start') or 0), 0.0), duration)
    end = min(max(float(edit.get('end') if edit.get('end') is not None else duration), start), duration)
    cut = edit.get('cut', 'none')
    if cut == 'keep':
        graph, length = f'[0:a]atrim=start={start:.3f}:end={end:.3f},asetpts=PTS-STARTPTS[cut]', end - start
    elif cut == 'remove':
        parts = ([f'[0:a]atrim=end={start:.3f},asetpts=PTS-STARTPTS[p0]'] if start > 0 else []) + \
                ([f'[0:a]atrim=start={end:.3f},asetpts=PTS-STARTPTS[p1]'] if end < duration else [])
        if not parts:
            raise RuntimeError('Cutting out the whole track leaves nothing.')
        labels = ''.join(p[p.rindex('['):] for p in parts)
        graph = ';'.join(parts) + f';{labels}concat=n={len(parts)}:v=0:a=1[cut]'
        length = duration - (end - start)
    else:
        graph, length = '[0:a]anull[cut]', duration
    after = []
    fade_in, fade_out = min(float(edit.get('fade_in') or 0), length), min(float(edit.get('fade_out') or 0), length)
    if fade_in > 0:
        after.append(f'afade=t=in:st=0:d={fade_in:.3f}')
    if fade_out > 0:
        after.append(f'afade=t=out:st={max(0.0, length - fade_out):.3f}:d={fade_out:.3f}')
    if float(edit.get('gain_db') or 0) and not edit.get('normalize'):
        after.append(f'volume={float(edit["gain_db"]):.2f}dB')
    graph += ';[cut]' + (','.join(after) or 'anull') + '[out]'
    rate, channels = info.get('sample_rate') or 48000, info.get('channels') or 2
    ffmpeg(['-i', source, '-filter_complex', graph, '-map', '[out]', '-ar', str(rate), '-ac', str(channels), '-c:a', 'pcm_s16le', target])
    if edit.get('normalize'):
        peak = peak_db(target)
        if peak is not None and abs(peak + 0.1) > 0.05:
            louder = target + '.louder.wav'
            ffmpeg(['-i', target, '-af', f'volume={-0.1 - peak:.2f}dB', '-c:a', 'pcm_s16le', louder])
            os.replace(louder, target)


def reference_wav(source: str, target: str, seconds: float) -> str:
    """A voice to clone as mono 44.1 kHz WAV, at most seconds long (the models read a few seconds to half a minute)."""
    ffmpeg(['-i', source, '-vn', '-t', f'{seconds:.3f}', '-ac', '1', '-ar', '44100', '-c:a', 'pcm_s16le', target])
    return target


def wait_for(work, report, cancelled, stop, what: str = 'sound', interruptible: bool = True):
    """Runs work (a call that blocks for minutes: a model starting, a voice being made) in a thread, telling Atelier the
    request is alive meanwhile, and stops it (stop) when the owner cancels. An install is not interruptible: it ends
    first, then the cancellation counts."""
    box: dict = {}

    def go():
        try:
            box['value'] = work()
        except BaseException as error:  # noqa: B036 - handed to the caller's thread
            box['error'] = error

    thread = threading.Thread(target=go, daemon=True)
    thread.start()
    started = time.time()
    while thread.is_alive():
        thread.join(1)
        if interruptible and cancelled():
            stop()
            thread.join(30)
            raise Cancelled()
        if interruptible and time.time() - started > JOB_TIMEOUT:
            stop()
            raise RuntimeError(f'The {what} took more than {JOB_TIMEOUT // 60} minutes.')
        report(None)
    if 'error' in box:
        raise box['error']
    if cancelled():
        raise Cancelled()
    return box.get('value')


def uv(*args: str, cwd: str | None = None, env: dict | None = None, timeout: float = 3600) -> str:
    """uv, installed with pip when the runtime lacks it: it makes the voices' environments and installs into them."""
    command = ['uv'] if shutil.which('uv') else [sys.executable, '-m', 'uv']
    if command[0] != 'uv' and subprocess.run([*command, '--version'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode != 0:
        sh([sys.executable, '-m', 'pip', 'install', '-q', 'uv'], timeout=600)
    return sh([*command, *args], cwd=cwd, env=env, timeout=timeout)


class Sounds:
    """The tracks a sound request starts from (the voice it clones, the song it remixes or sings again), downloaded from
    Atelier in pieces as they are stored. Each: role (voice, source), path, transcript (what a voice says), duration."""

    def __init__(self):
        self.items: list[dict] = []
        self.files: list[str] = []

    @classmethod
    def fetch(cls, worker: 'Worker', job: dict, folder: str, report) -> 'Sounds':
        sounds = cls()
        os.makedirs(folder, exist_ok=True)
        entries = [e for e in job.get('inputs') or [] if e.get('kind') == 'audio']
        total = sum(int(e.get('size') or 0) for e in entries)
        done = 0
        for entry in entries:
            extension = AUDIO_EXTENSIONS.get(str(entry.get('mime') or '').split('/')[-1].split(';')[0], 'bin')
            path = os.path.join(folder, f'atelier-{job["id"]}-{entry["index"]}.{extension}')
            sounds.files.append(path)
            size = int(entry.get('size') or 0)
            with open(path, 'wb') as out:
                offset = 0
                while offset < size:
                    data = worker.api.fetch('media', {'job': job['id'], 'index': entry['index'], 'offset': offset})
                    if not data:
                        raise RuntimeError('Atelier sent an empty piece of a track.')
                    out.write(data)
                    offset += len(data)
                    done += len(data)
                    report('preparing', done, total)
            sounds.items.append({'role': entry.get('role'), 'path': path, 'transcript': str(entry.get('transcript') or '').strip(),
                                 'duration': float(entry.get('duration') or 0)})
        return sounds

    def get(self, role: str) -> dict | None:
        return next((s for s in self.items if s['role'] == role), None)

    def clean(self) -> None:
        for path in self.files:
            try:
                os.remove(path)
            except OSError:
                pass


def save_audio(source: list, prefix: str) -> dict:
    """ComfyUI's SaveAudio (FLAC, whole quality): the worker turns it into the format asked for."""
    return {'class_type': 'SaveAudio', 'inputs': {'audio': source, 'filename_prefix': prefix}}


class ComfyMusic(Engine):
    """A music model in ComfyUI. FILES: key -> (folder, name, url, GB); keys() picks those a request needs."""
    kind = 'audio'
    comfy = True
    FILES: dict[str, tuple[str, str, str, float]] = {}

    def keys(self, options: dict) -> list[str]:
        return list(self.FILES)

    def files(self, job: dict) -> list[tuple[str, str, str, float]]:
        return [self.FILES[k] for k in self.keys(job.get('options') or {})]

    def preload(self) -> list[tuple[str, str, str, float]]:
        return [self.FILES[k] for k in self.keys({})]

    def name(self, key: str) -> str:
        return self.FILES[key][1]

    def graph(self, worker: 'Worker', job: dict, seed: int, prefix: str, source: dict | None) -> tuple[dict, str]:
        raise NotImplementedError

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        comfy = worker.comfy
        sounds = Sounds.fetch(worker, job, os.path.join(worker.workdir, 'sounds'), report)
        staged = None
        try:
            worker.make_room(self)
            source = sounds.get('source')
            if source is not None:
                # LoadAudio reads from ComfyUI's input folder.
                staged = f'atelier-{job["id"]}-source.wav'
                audio_file(source['path'], os.path.join(comfy.input_dir(), staged))
                source = {'name': staged, 'duration': source['duration'] or sound_probe(source['path'])['duration']}
            seed = job['options'].get('seed')
            seed = seed if isinstance(seed, int) else random.randint(0, 2 ** 53)
            graph, output = self.graph(worker, job, seed, f'atelier/{job["id"]}', source)
            return comfy.run(graph, output, report, cancelled, what='sound'), {'seed': seed}
        finally:
            sounds.clean()
            if staged:
                try:
                    os.remove(os.path.join(comfy.input_dir(), staged))
                except OSError:
                    pass


class AceStep(ComfyMusic):
    """ACE-Step 1.5 (audio_ace_step_1_5_split; XL: audio_ace_step1_5_xl_turbo): the turbo model, 8 steps of euler at
    CFG 1 on AuraFlow sampling (shift 3), its language model planning the song's audio codes first from the caption,
    lyrics, tempo, key and meter. XL is the 4B model with its 4B planner. A remix starts from the track's own latent and
    changes it as much as asked (denoise), without the planner (the template's advice with an audio reference)."""
    id = 'ace-step-15'
    label = 'ACE-Step 1.5'
    min_mb = 14000
    HF = 'https://huggingface.co/Comfy-Org/ace_step_1.5_ComfyUI_files/resolve/main/split_files/'
    FILES = {
        'turbo': ('diffusion_models', 'acestep_v1.5_turbo.safetensors', HF + 'diffusion_models/acestep_v1.5_turbo.safetensors', 4.46),
        'xl': ('diffusion_models', 'acestep_v1.5_xl_turbo_bf16.safetensors', HF + 'diffusion_models/acestep_v1.5_xl_turbo_bf16.safetensors', 9.29),
        'clip': ('text_encoders', 'qwen_0.6b_ace15.safetensors', HF + 'text_encoders/qwen_0.6b_ace15.safetensors', 1.11),
        'planner': ('text_encoders', 'qwen_1.7b_ace15.safetensors', HF + 'text_encoders/qwen_1.7b_ace15.safetensors', 3.45),
        'planner_xl': ('text_encoders', 'qwen_4b_ace15.safetensors', HF + 'text_encoders/qwen_4b_ace15.safetensors', 7.8),
        'vae': ('vae', 'ace_1.5_vae.safetensors', HF + 'vae/ace_1.5_vae.safetensors', 0.32),
    }

    def keys(self, options: dict) -> list[str]:
        return ['xl', 'clip', 'planner_xl', 'vae'] if options.get('quality') == 'xl' else ['turbo', 'clip', 'planner', 'vae']

    def graph(self, worker: 'Worker', job: dict, seed: int, prefix: str, source: dict | None) -> tuple[dict, str]:
        o = job['options']
        p = o['prepared']
        xl = o.get('quality') == 'xl'
        remix = o.get('op') == 'remix' and source is not None
        duration = min(600.0, source['duration']) if remix else float(p['duration'])
        graph = {
            '1': {'class_type': 'UNETLoader', 'inputs': {'unet_name': self.name('xl' if xl else 'turbo'), 'weight_dtype': 'default'}},
            '2': {'class_type': 'DualCLIPLoader', 'inputs': {'clip_name1': self.name('clip'), 'clip_name2': self.name('planner_xl' if xl else 'planner'),
                                                             'type': 'ace', 'device': 'default'}},
            '3': {'class_type': 'VAELoader', 'inputs': {'vae_name': self.name('vae')}},
            '4': {'class_type': 'ModelSamplingAuraFlow', 'inputs': {'model': ['1', 0], 'shift': 3.0}},
            '5': {'class_type': 'TextEncodeAceStepAudio1.5', 'inputs': {
                'clip': ['2', 0], 'tags': p['tags'], 'lyrics': p['lyrics'], 'seed': seed, 'bpm': int(p['bpm']), 'duration': duration,
                'timesignature': str(p['timesignature']), 'language': p['language'], 'keyscale': p['keyscale'], 'generate_audio_codes': not remix,
                'cfg_scale': 2.0, 'temperature': 0.85, 'top_p': 0.9, 'top_k': 0, 'min_p': 0.0}},
            '6': {'class_type': 'ConditioningZeroOut', 'inputs': {'conditioning': ['5', 0]}},
            '8': {'class_type': 'KSampler', 'inputs': {'model': ['4', 0], 'seed': seed, 'steps': 8, 'cfg': 1.0, 'sampler_name': 'euler', 'scheduler': 'simple',
                                                       'positive': ['5', 0], 'negative': ['6', 0], 'latent_image': ['7', 0],
                                                       'denoise': float(o.get('strength', 0.6)) if remix else 1.0}},
            '9': {'class_type': 'VAEDecodeAudio', 'inputs': {'samples': ['8', 0], 'vae': ['3', 0]}},
            '10': save_audio(['9', 0], prefix),
        }
        if remix:
            graph['11'] = {'class_type': 'LoadAudio', 'inputs': {'audio': source['name']}}
            graph['7'] = {'class_type': 'VAEEncodeAudio', 'inputs': {'audio': ['11', 0], 'vae': ['3', 0]}}
        else:
            graph['7'] = {'class_type': 'EmptyAceStep1.5LatentAudio', 'inputs': {'seconds': duration, 'batch_size': 1}}
        return graph, '10'


class YuE2(ComfyMusic):
    """YuE2 3B in 8 bits (audio_yue2_text2music): it writes the song's score in ABC notation first (melody and chords,
    or the melody only; or no score), then the music tokens, then 32 steps of dpm_2 decode them. A new style of a track
    of the library (audio_yue2_music_cover) takes its melody with SheetSage2 instead of writing one."""
    id = 'yue2'
    label = 'YuE2 (3B)'
    min_mb = 14000
    HF = 'https://huggingface.co/Comfy-Org/YuE2/resolve/main/'
    FILES = {
        'model': ('checkpoints', 'yue2_3b_int8_convrot.safetensors', HF + 'checkpoints/yue2_3b_int8_convrot.safetensors', 3.69),
        'sheetsage': ('audio_encoders', 'sheetsage2_bf16.safetensors', HF + 'audio_encoders/sheetsage2_bf16.safetensors', 1.29),
    }

    def keys(self, options: dict) -> list[str]:
        return ['model', 'sheetsage'] if options.get('op') == 'restyle' else ['model']

    def graph(self, worker: 'Worker', job: dict, seed: int, prefix: str, source: dict | None) -> tuple[dict, str]:
        o = job['options']
        p = o['prepared']
        restyle = o.get('op') == 'restyle' and source is not None
        plan = 'melody' if restyle else p.get('abc', 'full')
        graph = {
            '1': {'class_type': 'CheckpointLoaderSimple', 'inputs': {'ckpt_name': self.name('model')}},
            '3': {'class_type': 'YuE2GenerateMusic', 'inputs': {
                'clip': ['1', 1], 'style': p['style'], 'lyrics': p['lyrics'], 'abc': ['2', 0], 'seed': seed, 'mode': plan if plan in ('full', 'melody') else 'full',
                'max_duration': float(p['max_duration']), 'temperature': 1.0, 'top_p': 0.95, 'top_k': 100, 'repetition_penalty': 1.2}},
            '4': {'class_type': 'EmptyYuE2LatentAudio', 'inputs': {'seconds': ['3', 1], 'batch_size': 1}},
            '5': {'class_type': 'ConditioningZeroOut', 'inputs': {'conditioning': ['3', 0]}},
            '6': {'class_type': 'KSampler', 'inputs': {'model': ['1', 0], 'seed': seed, 'steps': 32, 'cfg': 1.0, 'sampler_name': 'dpm_2', 'scheduler': 'sgm_uniform',
                                                       'positive': ['3', 0], 'negative': ['5', 0], 'latent_image': ['4', 0], 'denoise': 1.0}},
            '7': {'class_type': 'VAEDecodeAudio', 'inputs': {'samples': ['6', 0], 'vae': ['1', 2]}},
            '8': save_audio(['7', 0], prefix),
        }
        if restyle:
            graph['9'] = {'class_type': 'AudioEncoderLoader', 'inputs': {'audio_encoder_name': self.name('sheetsage')}}
            graph['10'] = {'class_type': 'LoadAudio', 'inputs': {'audio': source['name']}}
            graph['2'] = {'class_type': 'SheetSage2AudioToABC', 'inputs': {'audio_encoder': ['9', 0], 'audio': ['10', 0], 'mode': 'melody'}}
        elif plan in ('full', 'melody'):
            graph['2'] = {'class_type': 'YuE2GenerateABC', 'inputs': {
                'clip': ['1', 1], 'style': p['style'], 'lyrics': p['lyrics'], 'seed': seed, 'mode': plan, 'max_abc_tokens': 8192, 'temperature': 0.7,
                'top_p': 0.9, 'top_k': 30, 'repetition_penalty': 1.005, 'penalty_window': 100}}
        else:
            graph['3']['inputs']['abc'] = ''
        return graph, '8'


class MiniMaxMusic3(ComfyMusic):
    """MiniMax Music 3 (audio_minimax_music_3): its text encoder writes the song's acoustic plan from the caption (Global
    Metadata, Vocal Details, Arrangement) and the lyrics, then 30 steps of euler at CFG 1.7 make it. The 8-bit model
    fits an L4; on a GPU under 40 GB the sound is decoded in tiles, as the template does to save memory."""
    id = 'minimax-music3'
    label = 'MiniMax Music 3'
    min_mb = 20000
    HF = 'https://huggingface.co/Comfy-Org/MiniMax-Music-3/resolve/main/'
    FILES = {
        'int8': ('diffusion_models', 'minimax_music3_dit_int8_convrot.safetensors', HF + 'diffusion_models/minimax_music3_dit_int8_convrot.safetensors', 2.33),
        'fp16': ('diffusion_models', 'minimax_music3_dit_fp16.safetensors', HF + 'diffusion_models/minimax_music3_dit_fp16.safetensors', 4.58),
        'clip': ('text_encoders', 'minimax_music3_text_encoder_pruned_int8_convrot.safetensors',
                 HF + 'text_encoders/minimax_music3_text_encoder_pruned_int8_convrot.safetensors', 8.57),
        'vae': ('vae', 'minimax_music3_dav.safetensors', HF + 'vae/minimax_music3_dav.safetensors', 0.21),
    }

    def keys(self, options: dict) -> list[str]:
        return ['fp16' if options.get('quality') == 'fp16' else 'int8', 'clip', 'vae']

    def graph(self, worker: 'Worker', job: dict, seed: int, prefix: str, source: dict | None) -> tuple[dict, str]:
        o = job['options']
        p = o['prepared']
        tiled = not worker.vram or worker.vram < 40000
        return {
            '1': {'class_type': 'UNETLoader', 'inputs': {'unet_name': self.name('fp16' if o.get('quality') == 'fp16' else 'int8'), 'weight_dtype': 'default'}},
            '2': {'class_type': 'CLIPLoader', 'inputs': {'clip_name': self.name('clip'), 'type': 'minimax', 'device': 'default'}},
            '3': {'class_type': 'VAELoader', 'inputs': {'vae_name': self.name('vae')}},
            '4': {'class_type': 'MiniMaxMusic3TextEncode', 'inputs': {'clip': ['2', 0], 'caption': p['caption'], 'lyrics': p['lyrics'], 'seed': seed,
                                                                      'max_duration': float(p['max_duration']), 'cfg_scale': 1.7, 'top_k': 50}},
            '5': {'class_type': 'EmptyMiniMaxMusic3LatentAudio', 'inputs': {'seconds': ['4', 1], 'batch_size': 1}},
            '6': {'class_type': 'ConditioningZeroOut', 'inputs': {'conditioning': ['4', 0]}},
            '7': {'class_type': 'KSampler', 'inputs': {'model': ['1', 0], 'seed': seed, 'steps': 30, 'cfg': 1.7, 'sampler_name': 'euler', 'scheduler': 'simple',
                                                       'positive': ['4', 0], 'negative': ['6', 0], 'latent_image': ['5', 0], 'denoise': 1.0}},
            '8': ({'class_type': 'VAEDecodeAudioTiled', 'inputs': {'samples': ['7', 0], 'vae': ['3', 0], 'tile_size': 1536, 'overlap': 64}} if tiled
                  else {'class_type': 'VAEDecodeAudio', 'inputs': {'samples': ['7', 0], 'vae': ['3', 0]}}),
            '9': save_audio(['8', 0], prefix),
        }, '9'


class StableAudio3(ComfyMusic):
    """Stable Audio 3 Medium (audio_stable_audio_3_medium): the T5Gemma encoder reads the prompt (TrackType: Music,
    Instrument or SFX, as Stability's prompting guide advises), 8 steps of lcm at CFG 1 make the length asked for."""
    id = 'stable-audio-3'
    label = 'Stable Audio 3 Medium'
    min_mb = 14000
    HF = 'https://huggingface.co/Comfy-Org/stable-audio-3/resolve/main/'
    FILES = {
        'model': ('checkpoints', 'stable_audio_3_medium.safetensors', HF + 'checkpoints/stable_audio_3_medium.safetensors', 8.59),
        'clip': ('text_encoders', 't5gemma_b_b_ul2.safetensors', HF + 'text_encoders/t5gemma_b_b_ul2.safetensors', 1.11),
    }

    def graph(self, worker: 'Worker', job: dict, seed: int, prefix: str, source: dict | None) -> tuple[dict, str]:
        p = job['options']['prepared']
        return {
            '1': {'class_type': 'CheckpointLoaderSimple', 'inputs': {'ckpt_name': self.name('model')}},
            '2': {'class_type': 'CLIPLoader', 'inputs': {'clip_name': self.name('clip'), 'type': 'stable_audio', 'device': 'default'}},
            '3': {'class_type': 'CLIPTextEncode', 'inputs': {'clip': ['2', 0], 'text': p['prompt']}},
            '4': {'class_type': 'CLIPTextEncode', 'inputs': {'clip': ['2', 0], 'text': ''}},
            '5': {'class_type': 'EmptyLatentAudio', 'inputs': {'seconds': float(p['seconds']), 'batch_size': 1}},
            '6': {'class_type': 'KSampler', 'inputs': {'model': ['1', 0], 'seed': seed, 'steps': 8, 'cfg': 1.0, 'sampler_name': 'lcm', 'scheduler': 'simple',
                                                       'positive': ['3', 0], 'negative': ['4', 0], 'latent_image': ['5', 0], 'denoise': 1.0}},
            '7': {'class_type': 'VAEDecodeAudio', 'inputs': {'samples': ['6', 0], 'vae': ['1', 2]}},
            '8': save_audio(['7', 0], prefix),
        }, '8'


# The voices' own servers. This one serves Qwen3-TTS, VoxCPM2 and Higgs Audio v3 through their Python packages; it runs
# with the model's environment (python atelier_voice.py <model> <port>), loads the model once and answers on 127.0.0.1.
VOICE_RUNNER = r'''"""A voice model of Atelier's GPU worker, in its own Python environment, answering on 127.0.0.1 only.
GET /health; POST /speak {text, voice, preset, instruct, language, reference, transcript, seed, out}: writes out (WAV)."""
import json
import re
import sys
import traceback
from http.server import BaseHTTPRequestHandler, HTTPServer

import numpy as np
import soundfile as sf
import torch

ENGINE, PORT = sys.argv[1], int(sys.argv[2])
# The direction a text starts with: Higgs' tags (<|emotion:awe|>), VoxCPM2's description in parentheses.
LEAD = re.compile(r'^\s*((?:<\|[^|]*\|>)+|\([^)]{0,800}\))')


def dtype():
    return torch.bfloat16 if torch.cuda.is_available() and torch.cuda.get_device_capability()[0] >= 8 else torch.float16


def pieces(text, limit=600):
    """A long text in pieces of about limit characters, cut after sentences, each with the text's leading direction,
    so no piece runs past what the model makes in one go."""
    match = LEAD.match(text)
    lead, rest = (match.group(1), text[match.end():]) if match else ('', text)
    out, current = [], ''
    for sentence in re.split(r'(?<=[.!?…])\s+|\n{2,}', rest.strip()):
        if current and len(current) + len(sentence) + 1 > limit:
            out.append(current)
            current = sentence
        else:
            current = (current + ' ' + sentence).strip()
    if current:
        out.append(current)
    return [lead + p for p in out] or [lead]


class Qwen:
    """Qwen3-TTS 1.7B: CustomVoice for its ready voices (with an instruction), VoiceDesign for a voice described in
    words, Base to clone (3 s or more, with the words said for the closest copy). One loaded at a time."""
    REPOS = {'preset': 'Qwen/Qwen3-TTS-12Hz-1.7B-CustomVoice', 'design': 'Qwen/Qwen3-TTS-12Hz-1.7B-VoiceDesign', 'clone': 'Qwen/Qwen3-TTS-12Hz-1.7B-Base'}

    def __init__(self):
        self.kind, self.model = None, None

    def load(self, kind):
        if self.kind != kind:
            from qwen_tts import Qwen3TTSModel
            self.model = None
            torch.cuda.empty_cache()
            self.model = Qwen3TTSModel.from_pretrained(self.REPOS[kind], device_map='cuda:0', dtype=dtype(), attn_implementation='sdpa')
            self.kind = kind
        return self.model

    def say(self, r, text):
        model = self.load(r['voice'])
        kw = {'text': text, 'language': r.get('language') or 'Auto'}
        if r['voice'] == 'preset':
            kw['speaker'] = r.get('preset') or 'Vivian'
            if r.get('instruct'):
                kw['instruct'] = r['instruct']
            wavs, rate = model.generate_custom_voice(**kw)
        elif r['voice'] == 'design':
            wavs, rate = model.generate_voice_design(instruct=r.get('instruct') or '', **kw)
        else:
            words = r.get('transcript') or ''
            wavs, rate = model.generate_voice_clone(ref_audio=r['reference'], ref_text=words or None, x_vector_only_mode=not words, **kw)
        return np.asarray(wavs[0], dtype=np.float32).reshape(-1), rate


class Vox:
    """VoxCPM2: a voice described in parentheses before the text, or cloned from a clip (with its words and no
    direction it continues the clip, so the rhythm and emotion come too)."""

    def __init__(self):
        from voxcpm import VoxCPM
        self.model = VoxCPM.from_pretrained('openbmb/VoxCPM2', load_denoiser=False)

    def say(self, r, text):
        kw = {'text': text, 'cfg_value': 2.0, 'inference_timesteps': 10}
        if r.get('reference'):
            kw['reference_wav_path'] = r['reference']
            if r.get('transcript') and not LEAD.match(text):
                kw.update(prompt_wav_path=r['reference'], prompt_text=r['transcript'])
        return np.asarray(self.model.generate(**kw), dtype=np.float32).reshape(-1), self.model.tts_model.sample_rate


class Higgs:
    """Higgs Audio v3 4B through its transformers port (the one Higgs Audio Studio uses): tags for emotion, style,
    sounds and prosody inside the text; a clone from a clip, closer with the words it says."""
    REPO = 'multimodalart/higgs-audio-v3-tts-4b-transformers'

    def __init__(self):
        from transformers import AutoModelForCausalLM, AutoTokenizer
        self.tokenizer = AutoTokenizer.from_pretrained(self.REPO)
        self.model = AutoModelForCausalLM.from_pretrained(self.REPO, trust_remote_code=True, dtype=dtype()).to('cuda').eval()

    def say(self, r, text):
        kw = {'max_new_tokens': min(4096, 25 * (12 + len(text) // 10)), 'temperature': 0.8, 'top_p': 0.8, 'top_k': 30}
        if r.get('reference'):
            data, rate = sf.read(r['reference'], dtype='float32', always_2d=True)
            kw.update(reference_audio=torch.from_numpy(data).mean(dim=1), reference_sample_rate=rate)
            if r.get('transcript'):
                kw['reference_text'] = r['transcript']
        with torch.no_grad():
            audio = self.model.generate_speech(text, self.tokenizer, **kw)
        return audio.float().cpu().numpy().reshape(-1), int(getattr(self.model.config, 'sample_rate', 24000))


model = {'qwen3-tts': Qwen, 'voxcpm2': Vox, 'higgs-v3': Higgs}[ENGINE]()


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def answer(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        self.answer(200, {'ok': True}) if self.path == '/health' else self.answer(404, {'error': 'Not found'})

    def do_POST(self):
        if self.path != '/speak':
            return self.answer(404, {'error': 'Not found'})
        try:
            r = json.loads(self.rfile.read(int(self.headers.get('Content-Length') or 0)))
            if r.get('seed') is not None:
                torch.manual_seed(int(r['seed']))
                np.random.seed(int(r['seed']) % 2 ** 32)
            parts, rate = [], 24000
            for text in pieces(r['text']):
                wav, rate = model.say(r, text)
                parts += [wav, np.zeros(int(rate * 0.25), dtype=np.float32)]
            sf.write(r['out'], np.concatenate(parts[:-1]), rate)
            self.answer(200, {'rate': rate})
        except torch.cuda.OutOfMemoryError:
            torch.cuda.empty_cache()
            self.answer(500, {'error': 'The GPU ran out of memory: try a shorter text or a GPU with more memory.'})
        except Exception as error:
            traceback.print_exc()
            self.answer(500, {'error': (type(error).__name__ + ': ' + str(error))[:600]})


print('ready', flush=True)
HTTPServer(('127.0.0.1', PORT), Handler).serve_forever()
'''


class VoiceEngine(Engine):
    """A voice model outside ComfyUI: its own Python environment (the runtime's PyTorch under the model's packages),
    made on its first request in the session, and a server on 127.0.0.1 that keeps the model loaded for the next ones."""
    kind = 'audio'
    port = 0
    HEALTH = '/health'
    # Its first start downloads the model, and some compile kernels.
    STARTUP = 30 * 60
    # The longest voice clip it clones from (seconds).
    REFERENCE_SECONDS = 30.0
    PACKAGES: tuple[str, ...] = ()

    def __init__(self):
        self.process: subprocess.Popen | None = None
        self.home = ''

    def place(self, worker: 'Worker') -> None:
        if not self.home:
            self.home = os.path.join(os.path.dirname(os.path.abspath(worker.workdir)), 'atelier-voices', self.id)
            os.makedirs(self.home, exist_ok=True)

    @property
    def python(self) -> str:
        return os.path.join(self.home, 'venv', 'bin', 'python')

    @property
    def log_path(self) -> str:
        return os.path.join(self.home, 'server.log')

    def env(self, worker: 'Worker') -> dict:
        env = dict(os.environ)
        token = worker.downloads.hf_token if worker.downloads is not None else None
        if token:
            env['HF_TOKEN'] = token
        return env

    def spec(self) -> str:
        return json.dumps([VERSION, self.PACKAGES])

    def installed(self) -> bool:
        try:
            with open(os.path.join(self.home, 'installed.json')) as f:
                return f.read() == self.spec()
        except OSError:
            return False

    def venv(self, *packages: str) -> None:
        if not os.path.isfile(self.python):
            uv('venv', '--python', sys.executable, '--system-site-packages', os.path.join(self.home, 'venv'), timeout=600)
        if packages:
            uv('pip', 'install', '--python', self.python, *packages)

    def install(self, worker: 'Worker') -> None:
        self.venv(*self.PACKAGES)

    def command(self, worker: 'Worker') -> tuple[list[str], str]:
        raise NotImplementedError

    def alive(self) -> bool:
        return self.process is not None and self.process.poll() is None

    def stop(self) -> None:
        if self.alive():
            self.process.terminate()
            try:
                self.process.wait(20)
            except subprocess.TimeoutExpired:
                self.process.kill()
        self.process = None

    def log_tail(self, lines: int = 12) -> str:
        try:
            with open(self.log_path, 'rb') as f:
                f.seek(max(0, os.path.getsize(self.log_path) - 20000))
                text = f.read().decode('utf-8', 'replace')
            return ' | '.join(line.strip() for line in text.strip().splitlines()[-lines:])[-900:]
        except OSError:
            return ''

    def url(self, path: str) -> str:
        return f'http://127.0.0.1:{self.port}{path}'

    def get(self, path: str, timeout: float = 30):
        with urllib.request.urlopen(self.url(path), timeout=timeout) as response:
            return json.loads(response.read() or b'{}')

    def post(self, path: str, body: dict, timeout: float = JOB_TIMEOUT) -> bytes:
        request = urllib.request.Request(self.url(path), data=json.dumps(body).encode(), headers={'Content-Type': 'application/json'})
        try:
            with urllib.request.urlopen(request, timeout=timeout) as response:
                return response.read()
        except urllib.error.HTTPError as error:
            text = error.read().decode('utf-8', 'replace')
            try:
                detail = json.loads(text)
                text = detail.get('error') or detail.get('detail') or detail.get('message') or text
            except (ValueError, AttributeError):
                pass
            raise RuntimeError(f'{self.label}: {str(text)[:600]}') from None
        except (urllib.error.URLError, ConnectionError, TimeoutError) as error:
            if not self.alive():
                raise RuntimeError(f'{self.label} stopped while making the voice (often out of memory): ' + self.log_tail()) from None
            raise RuntimeError(f'{self.label} did not answer: {error}') from None

    def start(self, worker: 'Worker', report, cancelled) -> None:
        """Installs the environment (once per runtime) and starts the server, waiting until it answers."""
        self.place(worker)
        if self.alive():
            return
        if not self.installed():
            report('download', message=f'Installing {self.label} in this runtime (once per session)')
            worker.say(f'Installing {self.label}', 'busy')
            wait_for(lambda: self.install(worker), report, cancelled, lambda: None, interruptible=False)
            with open(os.path.join(self.home, 'installed.json'), 'w') as f:
                f.write(self.spec())
        report('loading')
        args, cwd = self.command(worker)
        log(f'Starting {self.label}.')
        logfile = open(self.log_path, 'ab')
        self.process = subprocess.Popen(args, cwd=cwd, env=self.env(worker), stdout=logfile, stderr=subprocess.STDOUT)
        until = time.time() + self.STARTUP

        def ready():
            while time.time() < until:
                if self.process is None or self.process.poll() is not None:
                    raise RuntimeError(f'{self.label} stopped while starting: ' + self.log_tail())
                try:
                    self.get(self.HEALTH, timeout=5)
                    return
                except Exception:
                    time.sleep(3)
            self.stop()
            raise RuntimeError(f'{self.label} did not start in {self.STARTUP // 60} minutes: ' + self.log_tail())

        wait_for(ready, report, cancelled, self.stop)

    def speak(self, worker: 'Worker', job: dict, reference: dict | None, seed: int, out: str) -> None:
        raise NotImplementedError

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        folder = os.path.join(worker.workdir, 'sounds')
        sounds = Sounds.fetch(worker, job, folder, report)
        try:
            worker.make_room(self)
            self.start(worker, report, cancelled)
            voice = sounds.get('voice')
            reference = None
            if voice is not None:
                path = reference_wav(voice['path'], os.path.join(folder, f'atelier-{job["id"]}-voice.wav'), self.REFERENCE_SECONDS)
                sounds.files.append(path)
                reference = {'path': path, 'transcript': voice['transcript']}
            seed = job['options'].get('seed')
            seed = seed % 2 ** 32 if isinstance(seed, int) else random.randint(0, 2 ** 31 - 1)
            out = os.path.join(worker.workdir, f'voice-{job["id"]}.wav')
            report('generating')
            wait_for(lambda: self.speak(worker, job, reference, seed, out), report, cancelled, self.stop, what='voice')
            if not os.path.isfile(out) or os.path.getsize(out) < 100:
                raise RuntimeError(f'{self.label} made no sound.')
            return out, {'seed': seed}
        finally:
            sounds.clean()


class RunnerVoice(VoiceEngine):
    """A voice served by VOICE_RUNNER with the model's Python package."""

    def command(self, worker: 'Worker') -> tuple[list[str], str]:
        script = os.path.join(self.home, 'atelier_voice.py')
        with open(script, 'w') as f:
            f.write(VOICE_RUNNER)
        return [self.python, script, self.id, str(self.port)], self.home

    def speak(self, worker: 'Worker', job: dict, reference: dict | None, seed: int, out: str) -> None:
        o, p = job['options'], job['options']['prepared']
        self.post('/speak', {'text': p['text'], 'voice': o.get('voice'), 'preset': o.get('preset'), 'instruct': p.get('instruct', ''),
                             'language': p.get('language_name') or 'Auto', 'reference': reference['path'] if reference else None,
                             'transcript': reference['transcript'] if reference else '', 'seed': seed, 'out': out})


class Qwen3Tts(RunnerVoice):
    id = 'qwen3-tts'
    label = 'Qwen3-TTS (1.7B)'
    min_mb = 14000
    port = 8791
    PACKAGES = ('qwen-tts', 'soundfile')


class VoxCpm2(RunnerVoice):
    id = 'voxcpm2'
    label = 'VoxCPM2 (2B)'
    min_mb = 14000
    port = 8792
    PACKAGES = ('voxcpm', 'soundfile')


class Higgs3(RunnerVoice):
    id = 'higgs-v3'
    label = 'Higgs Audio v3 (4B)'
    min_mb = 20000
    port = 8793
    PACKAGES = ('transformers>=5.5', 'accelerate', 'soundfile', 'sentencepiece', 'protobuf')


def b64file(path: str) -> str:
    with open(path, 'rb') as f:
        return base64.b64encode(f.read()).decode()


class FishDrama3(VoiceEngine):
    """Fish Audio Drama 3 with fish-speech's own API server (tools/api_server.py), weights from fishaudio/drama-3. It needs
    48 GB or more (FP8 experts); cues in brackets go inside the text, and a clone takes the words its clip says."""
    id = 'fish-drama3'
    label = 'Fish Audio Drama 3'
    min_mb = 70000
    port = 8794
    HEALTH = '/v1/health'
    STARTUP = 45 * 60
    REPO = 'https://github.com/fishaudio/fish-speech'
    PACKAGES = ('fish-speech', 'drama-3')

    @property
    def code(self) -> str:
        return os.path.join(self.home, 'fish-speech')

    def install(self, worker: 'Worker') -> None:
        if not os.path.isfile(os.path.join(self.code, 'pyproject.toml')):
            sh(['git', 'clone', '--quiet', '--depth', '1', self.REPO, self.code], timeout=900)
        if shutil.which('apt-get'):
            # Its audio packages build against these (fish-speech's installation guide).
            sh(['apt-get', 'install', '-y', '-qq', 'portaudio19-dev', 'libsox-dev'], timeout=900, check=False)
        self.venv('-e', self.code, 'huggingface_hub')
        fetch = ("import os,sys;from huggingface_hub import snapshot_download,hf_hub_download;d=sys.argv[1];"
                 "snapshot_download('fishaudio/drama-3',local_dir=os.path.join(d,'drama-3'));"
                 "os.path.isfile(os.path.join(d,'drama-3','codec.pth')) or hf_hub_download('fishaudio/s2-pro','codec.pth',local_dir=os.path.join(d,'s2-pro'))")
        subprocess.run([self.python, '-c', fetch, os.path.join(self.code, 'checkpoints')], env=self.env(worker), check=True, timeout=7200,
                       stdout=subprocess.DEVNULL, stderr=subprocess.STDOUT)

    def command(self, worker: 'Worker') -> tuple[list[str], str]:
        return [self.python, 'tools/api_server.py', '--listen', f'127.0.0.1:{self.port}', '--llama-checkpoint-path', 'checkpoints/drama-3',
                '--device', 'cuda:0'], self.code

    def speak(self, worker: 'Worker', job: dict, reference: dict | None, seed: int, out: str) -> None:
        p = job['options']['prepared']
        body = {'text': p['text'], 'format': 'wav', 'seed': seed, 'normalize': True, 'references': []}
        if reference is not None:
            body['references'] = [{'audio': b64file(reference['path']), 'text': reference['transcript']}]
        with open(out, 'wb') as f:
            f.write(self.post('/v1/tts', body))


class Zonos3(VoiceEngine):
    """ZONOS3-Mini with Zyphra's own CUDA server (servers/sgl, on Mini-SGLang): ready voices by id, a clone from a clip
    without its words, and doses of emotion and delivery (its steering controls). Its first start compiles kernels."""
    id = 'zonos3-mini'
    label = 'ZONOS3-Mini'
    min_mb = 20000
    port = 1919
    HEALTH = '/v2/health'
    STARTUP = 45 * 60
    REFERENCE_SECONDS = 60.0
    REPO = 'https://github.com/Zyphra/ZONOS3'
    PACKAGES = ('ZONOS3', 'sgl')
    LANGUAGES = {'pt_br': 'Portuguese', 'en_us': 'English', 'es': 'Spanish', 'fr_fr': 'French', 'it': 'Italian', 'de': 'German', 'ja': 'Japanese',
                 'ko': 'Korean', 'cmn': 'Chinese', 'ru': 'Russian'}

    @property
    def code(self) -> str:
        return os.path.join(self.home, 'ZONOS3')

    def env(self, worker: 'Worker') -> dict:
        env = super().env(worker)
        # Its scripts look for the CUDA toolkit in /usr/local/cuda-12.8; Colab has it in /usr/local/cuda.
        if not os.path.isdir(env.get('CUDA_HOME') or '/usr/local/cuda-12.8') and os.path.isdir('/usr/local/cuda'):
            env['CUDA_HOME'] = '/usr/local/cuda'
        return env

    def install(self, worker: 'Worker') -> None:
        if not os.path.isfile(os.path.join(self.code, 'pyproject.toml')):
            sh(['git', 'clone', '--quiet', '--depth', '1', '--recurse-submodules', '--shallow-submodules', self.REPO, self.code], timeout=1800)
        uv('sync', '--locked', '--all-packages', cwd=self.code, env=self.env(worker), timeout=3600)

    def command(self, worker: 'Worker') -> tuple[list[str], str]:
        return ['bash', 'servers/sgl/scripts/serve.sh', '--port', str(self.port)], self.code

    def voice_id(self, preset: str | None, language: str) -> str | None:
        try:
            ids = [str(s.get('id')) for s in self.get('/v2/speakers').get('speakers') or []]
        except Exception:
            return None
        if preset and preset in ids:
            return preset
        name = self.LANGUAGES.get(language, '')
        short = language.split('_')[0]
        return next((i for i in ids if name and i.startswith(name + '/')), None) or next((i for i in ids if f'_{short}_' in i), None) or (ids[0] if ids else None)

    def speak(self, worker: 'Worker', job: dict, reference: dict | None, seed: int, out: str) -> None:
        o, p = job['options'], job['options']['prepared']
        body = {'text': p['text'], 'language': p.get('language_code') or 'en_us', 'format': 'wav', 'stream': False, 'seed': seed}
        if p.get('controls'):
            body['controls'] = p['controls']
        if reference is not None:
            body['speaker_audio_base64'] = b64file(reference['path'])
        else:
            voice = self.voice_id(o.get('preset'), body['language'])
            if voice:
                body['speaker_embedding_id'] = voice
        with open(out, 'wb') as f:
            f.write(self.post('/v2/generate', body))


class SoundEdit(Engine):
    """Cuts, fades and volume (Atelier's sound editor, for clients without the page's: MCP edit_audio), made with ffmpeg
    on the track as it is stored: no model and no GPU memory."""
    id = 'edit'
    label = 'Sound editor'
    kind = 'audio'

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        sounds = Sounds.fetch(worker, job, os.path.join(worker.workdir, 'sounds'), report)
        try:
            source = sounds.get('source') or (sounds.items[0] if sounds.items else None)
            if source is None:
                raise RuntimeError('The track to edit did not come with the request.')
            report('generating')
            path = os.path.join(worker.workdir, f'edit-{job["id"]}.wav')
            edit_sound(source['path'], path, job['options'].get('edit') or {}, sound_probe(source['path']))
            return path, {}
        finally:
            sounds.clean()


class FakeSound(Engine):
    """A stand-in for a voice or music model that makes a tone with ffmpeg, for checking the worker and Atelier without
    a GPU. It downloads the tracks the request starts from, as the models do (digests: what it got)."""
    kind = 'audio'

    def __init__(self, engine: str, steps: int = 3, pause: float = 0.2):
        self.id = engine
        self.label = f'Test tone ({engine})'
        self.steps = steps
        self.pause = pause
        self.digests: list[str] = []
        self.options: dict = {}

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        o = job['options']
        p = o.get('prepared') or {}
        if 'fail' in (p.get('text') or p.get('shown') or ''):
            raise RuntimeError('The test asked this request to fail.')
        self.options = o
        sounds = Sounds.fetch(worker, job, os.path.join(worker.workdir, 'sounds'), report)
        try:
            self.digests = []
            for item in sounds.items:
                with open(item['path'], 'rb') as f:
                    self.digests.append(hashlib.sha256(f.read()).hexdigest())
            report('loading')
            for step in range(1, self.steps + 1):
                time.sleep(self.pause)
                if cancelled():
                    raise Cancelled()
                report('generating', step, self.steps)
            seconds = min(float(o.get('seconds') or 0) or 1.0 + len(p.get('text') or '') / 40, 4.0)
            path = os.path.join(worker.workdir, f'tone-{job["id"]}.wav')
            ffmpeg(['-f', 'lavfi', '-i', f'sine=frequency={220 if o.get("mode") == "voice" else 330}:sample_rate=48000:duration={seconds:.2f}',
                    '-ac', '2', '-c:a', 'pcm_s16le', path], timeout=60)
        finally:
            sounds.clean()
        return path, {'seed': o.get('seed') if isinstance(o.get('seed'), int) else 1234}


# 3D models ------------------------------------------------------------------------------------------------------------
#
# A picture of the library becomes a 3D model (Atelier's Model3d): a mesh (GLB with PBR textures) from Pixal3D or
# TRELLIS.2, or a gaussian splat (SPZ) from Idol or TripoSplat. The workflows follow ComfyUI's official templates
# (comfyui-workflow-templates: 3d_pixal3d_trellis2_image_to_model, 3d_pixal3d_multi_views,
# 3d_idol_image_to_gaussian_splat, 3d_triposplat_image_to_gaussian_splat) node for node, without their previews; the
# input names come from the nodes' documentation (comfyui-embedded-docs). They have not run on a real GPU yet.

def glb_counts(path: str) -> dict:
    """The faces and vertices of a GLB's triangle meshes, read from its JSON chunk (nothing is decoded)."""
    try:
        with open(path, 'rb') as f:
            head = f.read(20)
            if head[:4] != b'glTF' or head[16:20] != b'JSON':
                return {}
            data = json.loads(f.read(int.from_bytes(head[12:16], 'little')))
        accessors = data.get('accessors') or []
        faces = vertices = 0
        for mesh in data.get('meshes') or []:
            for primitive in mesh.get('primitives') or []:
                if primitive.get('mode', 4) != 4:
                    continue
                position = (primitive.get('attributes') or {}).get('POSITION')
                count = int(accessors[position]['count']) if isinstance(position, int) and position < len(accessors) else 0
                vertices += count
                indices = primitive.get('indices')
                faces += (int(accessors[indices]['count']) if isinstance(indices, int) and indices < len(accessors) else count) // 3
        return {'faces': faces, 'vertices': vertices}
    except (OSError, ValueError, KeyError, TypeError):
        return {}


def spz_count(path: str) -> dict:
    """The gaussians of an SPZ (Niantic's format: gzip, then a 16-byte header with the number of points)."""
    import gzip
    try:
        with gzip.open(path, 'rb') as f:
            head = f.read(16)
        if len(head) == 16 and head[:4] == b'NGSP':
            return {'gaussians': int.from_bytes(head[8:12], 'little')}
    except (OSError, EOFError, ValueError):
        pass
    return {}


def jpeg_url(path: str, side: int = 1536) -> str:
    """A picture as a JPEG data URL of at most side pixels, for the model's cover."""
    Image, _, _ = pillow()
    with Image.open(path) as image:
        image.load()
        picture = Pictures.flat(image, (0, 0, 0))
    picture.thumbnail((side, side), Image.LANCZOS)
    out = io.BytesIO()
    picture.save(out, 'JPEG', quality=88, optimize=True)
    return 'data:image/jpeg;base64,' + base64.b64encode(out.getvalue()).decode()


def fetch_views(worker: 'Worker', job: dict, folder: str, report) -> list[tuple[str, str, str]]:
    """The pictures of a 3D request (the front one, then the extra views), saved as PNGs where LoadImage reads them:
    (role, file name, path). A picture with transparency gets a white background; the model removes it anyway."""
    Image, _, ImageOps = pillow()
    os.makedirs(folder, exist_ok=True)
    roles = list(job.get('roles') or ['front'])
    count = int(job.get('images') or len(roles))
    saved = []
    for n in range(count):
        report('preparing', n, count)
        image = Image.open(io.BytesIO(worker.api.fetch('input', {'job': job['id'], 'index': n})))
        image.load()
        image = Pictures.fit(Pictures.flat(ImageOps.exif_transpose(image), (255, 255, 255)), 4)
        name = f'atelier-{job["id"]}-{n}.png'
        image.save(os.path.join(folder, name), 'PNG', compress_level=1)
        saved.append((roles[n] if n < len(roles) else 'front', name, os.path.join(folder, name)))
    return saved


def gone(*paths: str) -> None:
    for path in paths:
        try:
            os.remove(path)
        except OSError:
            pass


class Model3d(Engine):
    """A 3D model in ComfyUI. FILES: key -> (folder, name, url, GB); keys() picks those a request needs."""
    kind = '3d'
    comfy = True
    FILES: dict[str, tuple[str, str, str, float]] = {}

    def keys(self, options: dict) -> list[str]:
        return list(self.FILES)

    def files(self, job: dict) -> list[tuple[str, str, str, float]]:
        return [self.FILES[k] for k in self.keys(job.get('options') or {})]

    def preload(self) -> list[tuple[str, str, str, float]]:
        return [self.FILES[k] for k in self.keys({})]

    def name(self, key: str) -> str:
        return self.FILES[key][1]

    def graph(self, job: dict, views: list[tuple[str, str, str]], seed: int, prefix: str) -> tuple[dict, str, str]:
        """The workflow, the node that saves the 3D file and the node that saves the cover."""
        raise NotImplementedError

    def counts(self, path: str) -> dict:
        return {}

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        comfy = worker.comfy
        views = fetch_views(worker, job, comfy.input_dir(), report)
        try:
            worker.make_room(self)
            seed = (job.get('options') or {}).get('seed')
            seed = seed if isinstance(seed, int) and seed >= 0 else random.randint(0, 2 ** 50)
            graph, output, cover = self.graph(job, views, seed, f'atelier3d/{job["id"]}')
            path = comfy.run(graph, output, report, cancelled, what='3D model')
            poster = comfy.saved.get(cover)
            extra = {'seed': seed, **self.counts(path)}
            if poster:
                try:
                    extra['poster'] = jpeg_url(poster)
                finally:
                    gone(poster)
            return path, extra
        finally:
            gone(*(p for _, _, p in views))


BIREFNET = ('background_removal', 'birefnet.safetensors', 'https://huggingface.co/Comfy-Org/BiRefNet/resolve/main/background_removal/birefnet.safetensors', 0.42)


class Mesh3d(Model3d):
    """Pixal3D or TRELLIS.2 (3d_pixal3d_trellis2_image_to_model, whose switch picks one): the background removed
    (BiRefNet) and the object cut out at 1024 px, then three passes of the structure, shape and texture models (TRELLIS.2's
    pipeline, with the template's CFG overrides), the shape remeshed into one solid, decimated, unwrapped and baked
    into PBR textures (color, metal, roughness, normal map, ambient occlusion), saved as a GLB. Pixal3D first measures
    the picture's perspective (MoGe) and reads it with the camera's angle; its multi-view model (3d_pixal3d_multi_views)
    also takes the left, back and right views. The standard quality is lighter than the template's (1024 voxels, 2K
    textures, 200 thousand faces); high is the template's (1536, 4K, 700 thousand)."""
    min_mb = MIN_GPU_MB
    PIXAL = 'https://huggingface.co/Comfy-Org/Pixal3D/resolve/main/'
    FILES = {
        'dino': ('clip_vision', 'dino_v3_L_naf_fp32.safetensors', PIXAL + 'clip_vision/dino_v3_L_naf_fp32.safetensors', 1.13),
        'shape_vae': ('vae', 'trellis_2_shape_vae_bf16.safetensors', PIXAL + 'vae/trellis_2_shape_vae_bf16.safetensors', 1.02),
        'texture_vae': ('vae', 'trellis_2_texture_vae_bf16.safetensors', PIXAL + 'vae/trellis_2_texture_vae_bf16.safetensors', 0.9),
        'birefnet': BIREFNET,
        'moge': ('geometry_estimation', 'moge_2_vitl_normal_fp16.safetensors',
                 'https://huggingface.co/Comfy-Org/MoGe/resolve/main/geometry_estimation/moge_2_vitl_normal_fp16.safetensors', 0.63),
        'pixal3d': ('diffusion_models', 'pixal3d_int8_convrot.safetensors', PIXAL + 'diffusion_models/pixal3d_int8_convrot.safetensors', 5.2),
        'pixal3d_multiview': ('diffusion_models', 'pixal3d_multiview_int8_convrot.safetensors', PIXAL + 'diffusion_models/pixal3d_multiview_int8_convrot.safetensors', 5.2),
        'trellis2': ('diffusion_models', 'trellis_2_int8_convrot.safetensors',
                     'https://huggingface.co/Comfy-Org/TRELLIS.2/resolve/main/diffusion_models/trellis_2_int8_convrot.safetensors', 4.89),
    }
    # quality -> (voxels of the upsampled shape, texture size, most faces)
    QUALITY = {'standard': (1024, 2048, 200000), 'high': (1536, 4096, 700000)}
    pixal = True

    def keys(self, options: dict) -> list[str]:
        common = ['dino', 'shape_vae', 'texture_vae', 'birefnet']
        if not self.pixal:
            return common + ['trellis2']
        return common + (['pixal3d_multiview'] if options.get('views') else ['moge', 'pixal3d'])

    def counts(self, path: str) -> dict:
        return glb_counts(path)

    def graph(self, job: dict, views: list[tuple[str, str, str]], seed: int, prefix: str) -> tuple[dict, str, str]:
        o = job.get('options') or {}
        voxels, texture, faces = self.QUALITY.get(o.get('quality'), self.QUALITY['standard'])
        multi = self.pixal and len(views) > 1
        g: dict[str, dict] = {
            'bg_model': {'class_type': 'LoadBackgroundRemovalModel', 'inputs': {'bg_removal_name': self.name('birefnet')}},
            'dino': {'class_type': 'CLIPVisionLoader', 'inputs': {'clip_name': self.name('dino')}},
            'unet': {'class_type': 'UNETLoader', 'inputs': {'unet_name': self.name(('pixal3d_multiview' if multi else 'pixal3d') if self.pixal else 'trellis2'),
                                                            'weight_dtype': 'default'}},
            'shape_vae': {'class_type': 'VAELoader', 'inputs': {'vae_name': self.name('shape_vae')}},
            'texture_vae': {'class_type': 'VAELoader', 'inputs': {'vae_name': self.name('texture_vae')}},
        }
        # Each picture: its background removed and the object cut out, square, on black (TRELLIS.2 reads it framed
        # tight, Pixal3D with a margin).
        crops = {}
        for n, (role, name, _) in enumerate(views):
            g[f'load{n}'] = {'class_type': 'LoadImage', 'inputs': {'image': name}}
            g[f'mask{n}'] = {'class_type': 'RemoveBackground', 'inputs': {'bg_removal_model': ['bg_model', 0], 'image': [f'load{n}', 0]}}
            g[f'crop{n}'] = {'class_type': 'ImageCropToMask', 'inputs': {'images': [f'load{n}', 0], 'masks': [f'mask{n}', 0], 'width': 1024, 'height': 1024,
                                                                          'pad_factor': 1.1 if self.pixal else 1.0, 'grow_mask': 0, 'background': '#000000'}}
            crops[role] = [f'crop{n}', 0]
        front = crops.get('front') or next(iter(crops.values()))
        if multi:
            g['condition'] = {'class_type': 'Pixal3DMultiViewConditioning', 'inputs': {'clip_vision_model': ['dino', 0], 'fov': 20.0,
                                                                                       **{role: crop for role, crop in crops.items() if role in ('front', 'left', 'back', 'right')}}}
        elif self.pixal:
            g['moge_model'] = {'class_type': 'LoadMoGeModel', 'inputs': {'model_name': self.name('moge')}}
            g['moge'] = {'class_type': 'MoGeInference', 'inputs': {'moge_model': ['moge_model', 0], 'image': front, 'resolution_level': 9, 'fov_x_degrees': 0.0,
                                                                   'batch_size': 4, 'force_projection': True, 'apply_mask': True, 'refine_steps': 3}}
            g['fov'] = {'class_type': 'MoGeGeometryToFOV', 'inputs': {'moge_geometry': ['moge', 0], 'axis': 'horizontal', 'unit': 'degrees'}}
            g['condition'] = {'class_type': 'Pixal3DConditioning', 'inputs': {'clip_vision_model': ['dino', 0], 'image': front, 'camera_angle_x': ['fov', 0]}}
        else:
            g['condition'] = {'class_type': 'Trellis2Conditioning', 'inputs': {'clip_vision_model': ['dino', 0], 'image': front}}
        sampler = lambda model, positive, negative, latent, s, steps, cfg, scheduler: {'class_type': 'KSampler', 'inputs': {
            'model': model, 'seed': s % 2 ** 53, 'steps': steps, 'cfg': cfg, 'sampler_name': 'euler', 'scheduler': scheduler,
            'positive': positive, 'negative': negative, 'latent_image': latent, 'denoise': 1.0}}
        g.update({
            # The template's guidance: the CFG is overridden near the end of the structure and shape passes, and rescaled.
            'cfg_structure': {'class_type': 'CFGOverride', 'inputs': {'model': ['unet', 0], 'cfg': 1.0, 'start_percent': 0.667, 'end_percent': 1.0}},
            'cfg_shape': {'class_type': 'CFGOverride', 'inputs': {'model': ['unet', 0], 'cfg': 1.0, 'start_percent': 0.769, 'end_percent': 1.0}},
            'rescale_structure': {'class_type': 'RescaleCFG', 'inputs': {'model': ['cfg_structure', 0], 'multiplier': 0.7}},
            'rescale_shape': {'class_type': 'RescaleCFG', 'inputs': {'model': ['cfg_shape', 0], 'multiplier': 0.5}},
            'sampling': {'class_type': 'ModelSamplingSD3', 'inputs': {'model': ['rescale_structure', 0], 'shift': 5.0}},
            'empty': {'class_type': 'EmptyTrellis2LatentStructure', 'inputs': {'batch_size': 1}},
            'structure': sampler(['sampling', 0], ['condition', 0], ['condition', 1], ['empty', 0], seed, 12, 7.5, 'normal'),
            'voxels': {'class_type': 'VaeDecodeStructureTrellis2', 'inputs': {'samples': ['structure', 0], 'vae': ['shape_vae', 0], 'resolution': '32'}},
            'shape_stage': {'class_type': 'Trellis2ShapeStage', 'inputs': {'positive': ['condition', 0], 'negative': ['condition', 1], 'voxel': ['voxels', 0]}},
            'shape': sampler(['rescale_shape', 0], ['shape_stage', 0], ['shape_stage', 1], ['shape_stage', 2], seed + 1, 20, 7.5, 'normal'),
            'upsample_stage': {'class_type': 'Trellis2UpsampleStage', 'inputs': {'positive': ['shape_stage', 0], 'negative': ['shape_stage', 1], 'shape_latent': ['shape', 0],
                                                                               'vae': ['shape_vae', 0], 'target_resolution': voxels}},
            'upsample': sampler(['rescale_shape', 0], ['upsample_stage', 0], ['upsample_stage', 1], ['upsample_stage', 2], seed + 1, 12, 7.5, 'simple'),
            'mesh': {'class_type': 'VaeDecodeShapeTrellis', 'inputs': {'samples': ['upsample', 0], 'vae': ['shape_vae', 0]}},
            'texture_stage': {'class_type': 'Trellis2TextureStage', 'inputs': {'positive': ['upsample_stage', 0], 'negative': ['upsample_stage', 1], 'shape_latent': ['upsample', 0]}},
            'texture': sampler(['unet', 0], ['texture_stage', 0], ['texture_stage', 1], ['texture_stage', 2], seed + 2, 12, 1.0, 'normal'),
            'colors': {'class_type': 'VaeDecodeTextureTrellis', 'inputs': {'samples': ['texture', 0], 'vae': ['texture_vae', 0], 'shape_subdivides': ['mesh', 1]}},
            # One watertight solid (the template's settings; sign_mode is a dynamic combo whose own inputs go as sign_mode.*).
            'remesh': {'class_type': 'RemeshMesh', 'inputs': {'mesh': ['mesh', 0], 'resolution': 768, 'sign_mode': 'solid', 'sign_mode.fill': 20.0, 'sign_mode.qef': False,
                                                              'band': 1.0, 'project_back': 0.0, 'fix_poles': False, 'smooth_iters': 20,
                                                              'drop_small_components': 0.01, 'precluster_max_verts': 20000000}},
            'decimate': {'class_type': 'DecimateMesh', 'inputs': {'mesh': ['remesh', 0], 'target_face_count': faces, 'placement_mode': 'midpoint'}},
            'smooth': {'class_type': 'MeshSmoothNormals', 'inputs': {'mesh': ['decimate', 0], 'crease_angle': 180.0}},
            'unwrap': {'class_type': 'UnwrapMesh', 'inputs': {'mesh': ['smooth', 0], 'segmenter': 'pec', 'resolution': texture, 'padding': 1, 'weld_distance': 0.0002}},
            'bake': {'class_type': 'BakeTextureFromVoxel', 'inputs': {'mesh': ['unwrap', 0], 'voxel_colors': ['colors', 0], 'texture_size': texture, 'reference_mesh': ['mesh', 0]}},
            'normals': {'class_type': 'BakeNormalMapFromMesh', 'inputs': {'low_poly': ['unwrap', 0], 'high_poly': ['remesh', 0], 'resolution': min(texture, 2048),
                                                                          'cage_distance': 0.05, 'ignore_backfaces': True}},
            'occlusion': {'class_type': 'BakeAmbientOcclusion', 'inputs': {'low_poly': ['unwrap', 0], 'high_poly': ['remesh', 0], 'resolution': 1024, 'samples': 64,
                                                                           'max_distance': 0.71, 'strength': 1.0, 'bias': 0.01}},
            'textured': {'class_type': 'ApplyTextureToMesh', 'inputs': {'mesh': ['unwrap', 0], 'base_color': ['bake', 0], 'metallic': ['bake', 1], 'roughness': ['bake', 2],
                                                                        'occlusion': ['occlusion', 0], 'normal_map': ['normals', 0]}},
            'final': {'class_type': 'MeshSmoothNormals', 'inputs': {'mesh': ['textured', 0], 'crease_angle': 180.0}},
            'file': {'class_type': 'MeshToFile3D', 'inputs': {'mesh': ['final', 0]}},
            'save': {'class_type': 'SaveGLB', 'inputs': {'mesh': ['file', 0], 'filename_prefix': prefix}},
            # The cover until the page's viewer draws the model: the cut-out the model saw.
            'cover': {'class_type': 'SaveImage', 'inputs': {'images': front, 'filename_prefix': prefix + '-cover'}},
        })
        return g, 'save', 'cover'


class Pixal3D(Mesh3d):
    id = 'pixal3d'
    label = 'Pixal3D'
    pixal = True


class Trellis2(Mesh3d):
    id = 'trellis2'
    label = 'TRELLIS.2 (4B)'
    pixal = False

    def keys(self, options: dict) -> list[str]:
        return ['dino', 'shape_vae', 'texture_vae', 'birefnet', 'trellis2']


class Splat3d(Model3d):
    """Idol or TripoSplat (3d_idol_image_to_gaussian_splat, 3d_triposplat_image_to_gaussian_splat: the same nodes): the
    background removed (BiRefNet), the picture cropped square at 1024, 20 steps of dpmpp_2m at CFG 3, the splat decoded
    with as many gaussians as asked (262144 matches the model's density; the dense quality, 1048576, fills the
    surfaces) and saved as an SPZ, with a render from the default three-quarter view as its cover. About 7 GB at the
    peak: a T4 or an L4 is enough."""
    min_mb = 14000
    REPO = ''
    FILES: dict[str, tuple[str, str, str, float]] = {}
    GAUSSIANS = {'standard': 262144, 'high': 1048576}

    def counts(self, path: str) -> dict:
        return spz_count(path)

    def graph(self, job: dict, views: list[tuple[str, str, str]], seed: int, prefix: str) -> tuple[dict, str, str]:
        o = job.get('options') or {}
        name = views[0][1]
        g = {
            'load': {'class_type': 'LoadImage', 'inputs': {'image': name}},
            'bg_model': {'class_type': 'LoadBackgroundRemovalModel', 'inputs': {'bg_removal_name': self.name('birefnet')}},
            'mask': {'class_type': 'RemoveBackground', 'inputs': {'bg_removal_model': ['bg_model', 0], 'image': ['load', 0]}},
            'picture': {'class_type': 'TripoSplatPreprocessImage', 'inputs': {'image': ['load', 0], 'mask': ['mask', 0], 'erode_radius': 1, 'size': 1024}},
            'dino': {'class_type': 'CLIPVisionLoader', 'inputs': {'clip_name': self.name('dino')}},
            'vae': {'class_type': 'VAELoader', 'inputs': {'vae_name': self.name('vae')}},
            'decoder': {'class_type': 'VAELoader', 'inputs': {'vae_name': self.name('decoder')}},
            'unet': {'class_type': 'UNETLoader', 'inputs': {'unet_name': self.name('model'), 'weight_dtype': 'default'}},
            'condition': {'class_type': 'TripoSplatConditioning', 'inputs': {'clip_vision': ['dino', 0], 'vae': ['vae', 0], 'image': ['picture', 0]}},
            'sampler': {'class_type': 'KSampler', 'inputs': {'model': ['unet', 0], 'seed': seed % 2 ** 53, 'steps': 20, 'cfg': 3.0, 'sampler_name': 'dpmpp_2m',
                                                             'scheduler': 'simple', 'positive': ['condition', 0], 'negative': ['condition', 1],
                                                             'latent_image': ['condition', 2], 'denoise': 1.0}},
            'splat': {'class_type': 'VAEDecodeTripoSplat', 'inputs': {'samples': ['sampler', 0], 'vae': ['decoder', 0],
                                                                      'num_gaussians': self.GAUSSIANS.get(o.get('quality'), self.GAUSSIANS['standard']), 'seed': seed % 2 ** 53}},
            'file': {'class_type': 'SplatToFile3D', 'inputs': {'splat': ['splat', 0], 'format': 'spz'}},
            'save': {'class_type': 'SaveGLB', 'inputs': {'mesh': ['file', 0], 'filename_prefix': prefix}},
            # One still from the default three-quarter view, on the viewer's dark gray, for the cover.
            'render': {'class_type': 'RenderSplat', 'inputs': {'splat': ['splat', 0], 'width': 1024, 'height': 1024, 'frames': 1, 'splat_scale': 1.0, 'sharpen': 2.0,
                                                               'headlight_shading': 0.0, 'opacity_threshold': 0.0, 'render_style': 'color', 'background': '#26282c'}},
            'cover': {'class_type': 'SaveImage', 'inputs': {'images': ['render', 0], 'filename_prefix': prefix + '-cover'}},
        }
        return g, 'save', 'cover'


class Idol(Splat3d):
    id = 'idol'
    label = 'Idol'
    HF = 'https://huggingface.co/Comfy-Org/Idol/resolve/main/'
    FILES = {
        'model': ('diffusion_models', 'idol_fp16.safetensors', HF + 'diffusion_models/idol_fp16.safetensors', 0.71),
        'dino': ('clip_vision', 'dino_v3_vit_h_bf16.safetensors', HF + 'clip_vision/dino_v3_vit_h_bf16.safetensors', 1.57),
        'decoder': ('vae', 'idol_decoder_fp16.safetensors', HF + 'vae/idol_decoder_fp16.safetensors', 0.55),
        'vae': ('vae', 'flux2-vae.safetensors', HF + 'vae/flux2-vae.safetensors', 0.32),
        'birefnet': BIREFNET,
    }


class TripoSplat(Splat3d):
    id = 'triposplat'
    label = 'TripoSplat'
    HF = 'https://huggingface.co/VAST-AI/TripoSplat/resolve/main/'
    FILES = {
        'model': ('diffusion_models', 'triposplat_fp16.safetensors', HF + 'diffusion_models/triposplat_fp16.safetensors', 0.71),
        'dino': ('clip_vision', 'dino_v3_vit_h.safetensors', HF + 'clip_vision/dino_v3_vit_h.safetensors', 1.57),
        'decoder': ('vae', 'triposplat_vae_decoder_fp16.safetensors', HF + 'vae/triposplat_vae_decoder_fp16.safetensors', 0.55),
        'vae': ('vae', 'flux2-vae.safetensors', HF + 'vae/flux2-vae.safetensors', 0.32),
        'birefnet': BIREFNET,
    }


def fake_glb(path: str, color: tuple[float, float, float]) -> None:
    """A small GLB: a cube of one color with its normals, as a mesh model would send (glTF 2, one buffer)."""
    import struct
    faces = [((1, 0, 0), [(1, -1, -1), (1, 1, -1), (1, 1, 1), (1, -1, 1)]), ((-1, 0, 0), [(-1, -1, 1), (-1, 1, 1), (-1, 1, -1), (-1, -1, -1)]),
             ((0, 1, 0), [(-1, 1, -1), (-1, 1, 1), (1, 1, 1), (1, 1, -1)]), ((0, -1, 0), [(-1, -1, 1), (-1, -1, -1), (1, -1, -1), (1, -1, 1)]),
             ((0, 0, 1), [(1, -1, 1), (1, 1, 1), (-1, 1, 1), (-1, -1, 1)]), ((0, 0, -1), [(-1, -1, -1), (-1, 1, -1), (1, 1, -1), (1, -1, -1)])]
    positions, normals, indices = [], [], []
    for normal, corners in faces:
        start = len(positions)
        positions += [tuple(c * 0.5 for c in corner) for corner in corners]
        normals += [normal] * 4
        indices += [start, start + 1, start + 2, start, start + 2, start + 3]
    blob = b''.join(struct.pack('<3f', *p) for p in positions) + b''.join(struct.pack('<3f', *n) for n in normals) + struct.pack(f'<{len(indices)}H', *indices)
    blob += b'\0' * (-len(blob) % 4)
    gltf = {'asset': {'version': '2.0', 'generator': 'Atelier test'}, 'scene': 0, 'scenes': [{'nodes': [0]}], 'nodes': [{'mesh': 0}],
            'meshes': [{'primitives': [{'attributes': {'POSITION': 0, 'NORMAL': 1}, 'indices': 2, 'material': 0}]}],
            'materials': [{'pbrMetallicRoughness': {'baseColorFactor': [*color, 1.0], 'metallicFactor': 0.0, 'roughnessFactor': 0.6}}],
            'buffers': [{'byteLength': len(blob)}],
            'bufferViews': [{'buffer': 0, 'byteOffset': 0, 'byteLength': 288}, {'buffer': 0, 'byteOffset': 288, 'byteLength': 288},
                            {'buffer': 0, 'byteOffset': 576, 'byteLength': 72}],
            'accessors': [{'bufferView': 0, 'componentType': 5126, 'count': 24, 'type': 'VEC3', 'min': [-0.5] * 3, 'max': [0.5] * 3},
                          {'bufferView': 1, 'componentType': 5126, 'count': 24, 'type': 'VEC3'},
                          {'bufferView': 2, 'componentType': 5123, 'count': 36, 'type': 'SCALAR'}]}
    text = json.dumps(gltf).encode()
    text += b' ' * (-len(text) % 4)
    with open(path, 'wb') as f:
        f.write(b'glTF' + struct.pack('<II', 2, 12 + 8 + len(text) + 8 + len(blob)))
        f.write(struct.pack('<I', len(text)) + b'JSON' + text + struct.pack('<I', len(blob)) + b'BIN\0' + blob)


def fake_spz(path: str, points: int, color: tuple[float, float, float]) -> None:
    """A small SPZ (version 2): a ball of gaussians in one color, as a splat model would send."""
    import gzip
    import struct
    rng = random.Random(points)
    fraction = 12
    positions, alphas, colors, scales, rotations = bytearray(), bytearray(), bytearray(), bytearray(), bytearray()
    for _ in range(points):
        while True:
            x, y, z = (rng.uniform(-1, 1) for _ in range(3))
            if 0 < x * x + y * y + z * z <= 1:
                break
        for v in (x * 0.5, y * 0.5, z * 0.5):
            positions += (round(v * (1 << fraction)) & 0xFFFFFF).to_bytes(3, 'little')
        alphas.append(230)
        colors += bytes(max(0, min(255, round(((c - 0.5) / 0.282 * 0.15 + 0.5) * 255))) for c in color)
        scales += bytes([max(0, min(255, round((math.log(0.02) + 10) * 16)))] * 3)
        rotations += bytes([128, 128, 128])
    data = struct.pack('<IIIBBBB', 0x5053474E, 2, points, 0, fraction, 0, 0) + positions + alphas + colors + scales + rotations
    with gzip.open(path, 'wb') as f:
        f.write(data)


class Fake3d(Engine):
    """A stand-in for a 3D model that writes a small GLB (a cube) or SPZ (a ball of gaussians) and a cover with Pillow,
    for checking the worker and Atelier without a GPU. It downloads the pictures as the models do (digests: what it got)."""
    kind = '3d'

    def __init__(self, engine: str, steps: int = 3, pause: float = 0.2):
        self.id = engine
        self.label = f'Test shape ({engine})'
        self.steps = steps
        self.pause = pause
        self.digests: list[str] = []
        self.roles: list[str] = []

    def make(self, worker: 'Worker', job: dict, report, cancelled) -> tuple[str, dict]:
        Image, _, _ = pillow()
        o = job.get('options') or {}
        views = fetch_views(worker, job, os.path.join(worker.workdir, 'inputs'), report)
        try:
            self.roles = [role for role, _, _ in views]
            self.digests = []
            for _, _, path in views:
                with open(path, 'rb') as f:
                    self.digests.append(hashlib.sha256(f.read()).hexdigest())
            if o.get('seed') == 666:
                raise RuntimeError('The test asked this request to fail.')
            report('loading')
            for step in range(1, self.steps + 1):
                time.sleep(self.pause)
                if cancelled():
                    raise Cancelled()
                report('generating', step, self.steps)
            seed = o.get('seed') if isinstance(o.get('seed'), int) else 1234
            color = ((seed * 37) % 200 / 255 + 0.2, (seed * 91) % 200 / 255 + 0.2, (seed * 53) % 200 / 255 + 0.2)
            splat = o.get('kind') == 'splat'
            path = os.path.join(worker.workdir, f'shape-{job["id"]}.{"spz" if splat else "glb"}')
            if splat:
                fake_spz(path, 4096 if o.get('quality') == 'high' else 1024, color)
            else:
                fake_glb(path, color)
            cover = os.path.join(worker.workdir, f'shape-{job["id"]}-cover.png')
            Image.new('RGB', (512, 512), tuple(round(c * 255) for c in color)).save(cover)
            try:
                extra = {'seed': seed, 'poster': jpeg_url(cover), **(spz_count(path) if splat else glb_counts(path))}
            finally:
                gone(cover)
            return path, extra
        finally:
            gone(*(p for _, _, p in views))


MODEL3D_ENGINES = {'pixal3d': Pixal3D, 'trellis2': Trellis2, 'idol': Idol, 'triposplat': TripoSplat}


SOUND_ENGINES = {'ace-step-15': AceStep, 'yue2': YuE2, 'minimax-music3': MiniMaxMusic3, 'stable-audio-3': StableAudio3, 'higgs-v3': Higgs3,
                 'voxcpm2': VoxCpm2, 'qwen3-tts': Qwen3Tts, 'fish-drama3': FishDrama3, 'zonos3-mini': Zonos3}


ENGINES = {'h3': H3, 'h3-image': H3Image, **SOUND_ENGINES, 'edit': SoundEdit, **MODEL3D_ENGINES}


# ---------------------------------------------------------------------------------------------------------------------
# The worker
# ---------------------------------------------------------------------------------------------------------------------

def probe(path: str) -> dict:
    """What Atelier keeps about a video: width, height, duration, fps, frames and whether it has sound (ffprobe)."""
    data = json.loads(sh(['ffprobe', '-v', 'error', '-print_format', 'json', '-show_streams', '-show_format', path], timeout=120))
    video = next((s for s in data.get('streams', []) if s.get('codec_type') == 'video'), None)
    if video is None:
        raise RuntimeError('The video has no picture.')
    num, _, den = str(video.get('avg_frame_rate') or video.get('r_frame_rate') or '0/1').partition('/')
    fps = float(num) / float(den or 1) if float(den or 1) else 0.0
    duration = float(video.get('duration') or data.get('format', {}).get('duration') or 0)
    frames = int(video['nb_frames']) if str(video.get('nb_frames', '')).isdigit() else round(duration * fps)
    return {'width': int(video['width']), 'height': int(video['height']), 'duration': round(duration, 3), 'fps': round(fps, 3),
            'frames': frames, 'audio': any(s.get('codec_type') == 'audio' for s in data.get('streams', []))}


def poster(path: str, workdir: str) -> str:
    """The video's first frame as a JPEG data URL, for the library's tile."""
    target = os.path.join(workdir, 'poster.jpg')
    sh(['ffmpeg', '-y', '-v', 'error', '-i', path, '-frames:v', '1', '-vf', "scale='min(1536,iw)':-2", '-q:v', '3', target], timeout=120)
    with open(target, 'rb') as f:
        data = f.read()
    os.remove(target)
    return 'data:image/jpeg;base64,' + base64.b64encode(data).decode()


class Worker:
    def __init__(self, api: Atelier, engines: list[Engine], *, comfy: Comfy | None, downloads: Downloads | None, workdir: str,
                 shutdown: bool = True, max_jobs: int | None = None, preload: bool = True):
        self.api = api
        self.state = api.state
        self.engines = {e.id: e for e in engines}
        self.comfy = comfy
        self.downloads = downloads
        self.workdir = workdir
        self.shutdown_runtime = shutdown
        self.max_jobs = max_jobs
        self.preload = preload
        self.piece = 8 << 20
        self.max_bytes = 0
        self.gpu = ''
        self.vram = 0
        self.done = 0
        self.ended = threading.Event()
        self.revoked = False
        os.makedirs(workdir, exist_ok=True)

    # The state the page shows ------------------------------------------------------------------------------------------

    def say(self, message: str, phase: str | None = None) -> None:
        log(message)
        self.state.set(message=message[:300], **({'phase': phase} if phase else {}))

    def download_progress(self, _phase: str, done: int, total: int) -> None:
        self.state.set(phase='download', message=f'Downloading the models: {done / 1e9:.1f} of {total / 1e9:.1f} GB',
                       progress={'done': int(done // 1048576), 'total': int(total // 1048576)})

    def pulse(self) -> None:
        """A sign of life every 15 s while nothing else calls Atelier (downloads, long steps)."""
        while not self.ended.wait(5):
            if time.time() - self.api.last_call < 15:
                continue
            try:
                self.api.call('pulse', attempts=1, timeout=20)
            except Revoked:
                self.revoked = True
            except Exception:
                pass

    # The session ------------------------------------------------------------------------------------------------------

    def run(self) -> str:
        """Works until the runtime should turn off; returns why."""
        name, memory, _ = gpu_info()
        self.gpu = name or 'CPU'
        self.vram = memory
        self.state.set(gpu=self.gpu, vram=memory or None, engines=sorted(self.engines))
        # The real models only: the test patterns run anywhere. Checked before installing or downloading anything. A model
        # the GPU can't hold is left out (a T4 runs the voices and most songs, not the videos); none at all stops here.
        problem = gpu_problem(name, memory, list(self.engines.values()))
        if not problem:
            small = sorted(k for k, e in self.engines.items() if e.min_mb > memory)
            if small:
                log(f'This GPU is too small for {", ".join(small)}: their requests wait for a larger one.')
                self.engines = {k: e for k, e in self.engines.items() if e.min_mb <= memory}
        if problem:
            self.state.set(phase='setup', message=problem[:300])
        hello = self.api.call('hello')
        log(f'Connected to Atelier as {hello.get("account")} (worker {VERSION}, {self.gpu}{f", {memory // 1024} GB" if memory else ""}).')
        if hello.get('shared'):
            # Accounts that share this account's GPU: their requests come here too, each saved in its own library.
            log(f'This GPU is shared: it also makes the GPU requests of {", ".join(hello["shared"])}, each sent to their own library.')
        if problem:
            raise WrongGpu(problem)
        self.piece = int(hello.get('piece') or self.piece)
        self.max_bytes = int(hello.get('max_video_bytes') or 0)
        known = set(hello.get('engines') or [])
        self.engines = {k: v for k, v in self.engines.items() if not known or k in known}
        if not self.engines:
            raise RuntimeError('This Atelier server knows none of the worker\'s models. Update Atelier.')
        self.state.set(engines=sorted(self.engines))
        threading.Thread(target=self.pulse, daemon=True).start()
        try:
            if self.comfy is not None and not any(e.comfy for e in self.engines.values()):
                self.comfy = None
            if self.comfy is not None:
                self.comfy.install(lambda m: self.say(m, 'setup'))
                self.comfy.start(lambda m: self.say(m, 'setup'))
            if self.preload and self.downloads is not None:
                # The models of the requests waiting, or of the latest one: the others download when a request needs them.
                wanted = [e for e in hello.get('queued') or [] if e in self.engines]
                if not wanted and hello.get('recent') in self.engines:
                    wanted = [hello['recent']]
                elif not wanted and 'queued' not in hello:
                    wanted = list(self.engines)[:1]
                for engine in wanted:
                    self.downloads.ensure(self.engines[engine].preload(), self.download_progress)
            return self.loop()
        finally:
            self.ended.set()
            for engine in self.engines.values():
                if isinstance(engine, VoiceEngine):
                    engine.stop()

    def loop(self) -> str:
        idle_since = time.time()
        self.state.set(phase='ready', message='Waiting for requests', idle_since=int(idle_since), progress=None)
        log(f'Ready. The runtime turns off after {self.api.idle_minutes()} minutes without requests, or from Atelier.')
        while True:
            if self.revoked:
                return 'revoked'
            if self.api.stop_wanted():
                return 'asked'
            idle = time.time() - idle_since
            limit = self.api.idle_minutes() * 60
            if idle >= limit:
                return 'idle'
            if time.time() - self.api.last_contact > max(limit, 600):
                return 'unreachable'
            try:
                claim = {'engines': sorted(self.engines), 'wait': int(max(1, min(20, limit - idle)))}
                if self.vram > 0:
                    # A voice or a song whose model (at the quality asked for) needs more memory stays for a larger GPU.
                    claim['vram'] = int(self.vram)
                answer = self.api.call('claim', claim, timeout=60, attempts=3)
            except Revoked:
                return 'revoked'
            except Exception as error:
                log(f'Atelier did not answer ({error}). Trying again.')
                time.sleep(10)
                continue
            job = answer.get('job')
            if not job:
                continue
            self.process(job)
            self.done += 1
            idle_since = time.time()
            self.state.set(phase='ready', message='Waiting for requests', idle_since=int(idle_since), progress=None, making=None)
            if self.max_jobs is not None and self.done >= self.max_jobs:
                return 'done'

    # A request --------------------------------------------------------------------------------------------------------

    def process(self, job: dict) -> None:
        o = job.get('options') or {}
        engine = self.engines.get(o.get('engine', ''))
        kind = job.get('kind') if job.get('kind') in ('image', 'audio', '3d') else 'video'
        picture, sound, model = kind == 'image', kind == 'audio', kind == '3d'
        making = {'image': 'picture', 'audio': 'sound', 'video': 'video', '3d': '3D model'}[kind]
        started = time.time()
        if picture:
            log(f'Request {job["id"][:8]}: {engine.label if engine else o.get("engine")} {job.get("operation", "generate")}, '
                f'{o.get("quality")} (about {o.get("megapixels")} MP), {job.get("images", 0)} picture(s), {len(o.get("loras") or [])} LoRA(s).')
        elif sound:
            log(f'Request {job["id"][:8]}: {engine.label if engine else o.get("engine")} {job.get("operation") or o.get("mode")}, '
                f'{o.get("quality") or "standard"}, {len(job.get("inputs") or [])} track(s) to start from.')
        elif model:
            log(f'Request {job["id"][:8]}: {engine.label if engine else o.get("engine")} 3D ({o.get("format")}), {o.get("quality") or "standard"}, '
                f'{job.get("images", 1)} picture(s).')
        else:
            log(f'Request {job["id"][:8]}: {engine.label if engine else o.get("engine")} {o.get("mode")}, {o.get("seconds")} s, '
                f'{o.get("resolution")}, {o.get("quality")}.')
        self.state.set(phase='busy', message='Making a ' + making, making='3d' if model else making, progress=None)
        cancel = {'wanted': False}
        last = {'at': 0.0, 'phase': None}

        def report(phase: str | None, done: int | None = None, total: int | None = None, message: str = '') -> None:
            now = time.time()
            if phase is None:
                if now - last['at'] < 10:
                    return
                phase = last['phase'] or 'generating'
            elif phase == last['phase'] and done is None and now - last['at'] < 10:
                return
            elif phase == last['phase'] and now - last['at'] < 3 and (done is None or done != total):
                return
            last.update(at=now, phase=phase)
            body = {'job': job['id'], 'phase': phase, 'message': message}
            if done is not None and total:
                body.update(done=int(done), total=int(total))
                elapsed = now - started
                if phase == 'generating' and done > 0:
                    body['eta'] = int(elapsed / done * (total - done))
            self.state.set(progress={'done': int(done), 'total': int(total)} if done is not None and total else None)
            try:
                answer = self.api.call('progress', body, attempts=2, timeout=30)
                cancel['wanted'] = cancel['wanted'] or bool(answer.get('cancel'))
            except Gone:
                cancel['wanted'] = True
            except Revoked:
                self.revoked = True
                cancel['wanted'] = True
            except Exception as error:
                log(f'Could not report the progress ({error}).')

        try:
            if engine is None:
                raise RuntimeError(f'This worker does not run the model {o.get("engine")}.')
            if self.downloads is not None:
                files = engine.files(job)
                if any(not self.downloads.complete(f, n) for f, n, _, _ in files):
                    report('download', 0, 1)
                    self.downloads.ensure(files, lambda _p, done, total: report('download', int(done // 1048576), int(total // 1048576)))
            if kind != getattr(engine, 'kind', 'video'):
                raise RuntimeError(f'{engine.label} does not make {making}s.')
            if model and self.comfy is not None and engine.comfy and not self.comfy.alive():
                self.comfy.start(lambda m: self.say(m, 'busy'))
            path, extra = engine.make(self, job, report, lambda: cancel['wanted'])
            if cancel['wanted']:
                raise Cancelled()
            if sound:
                # In the format asked for, with a picture of its wave for the cover (an edit keeps its track's cover).
                made = path
                path = export_sound(made, str(o.get('format') or 'mp3'), os.path.join(self.workdir, f'sound-{job["id"]}'))
                if path != made:
                    os.remove(made)
                info = sound_probe(path)
                cover = '' if engine.id == 'edit' else waveform(path, self.workdir, job['id'])
            else:
                info = {} if picture or model else probe(path)
            # A 3D model's cover comes from its engine (a render of a splat, the cut-out a mesh was made from).
            cover = extra.pop('poster', '') if model else cover if sound else ''
            report('uploading', 0, 1)
            upload = self.upload(job['id'], path, report, kind)
            took = int(time.time() - started)
            result = self.api.call('finish', {'job': job['id'], 'upload': upload, 'took': took, 'gpu': self.gpu, **info, **extra,
                                              **({'poster': cover} if sound or model else {} if picture else {'poster': poster(path, self.workdir)})})
            self.state.set(loaded=engine.id)
            if picture:
                log(f'Request {job["id"][:8]} is in the library ({extra["width"]}x{extra["height"]}, made in {took} s).')
            elif sound:
                log(f'Request {job["id"][:8]} is in the library ({info["duration"]:.1f} s, {info["sample_rate"]} Hz, made in {took} s).')
            elif model:
                size = ', '.join(f'{extra[k]:,} {k}' for k in ('faces', 'gaussians') if extra.get(k))
                log(f'Request {job["id"][:8]} is in the library ({os.path.getsize(path) / 1048576:.1f} MB{", " + size if size else ""}, made in {took} s).')
            else:
                log(f'Request {job["id"][:8]} is in the library ({info["width"]}x{info["height"]}, {info["duration"]:.1f} s, made in {took} s).')
            try:
                os.remove(path)
            except OSError:
                pass
            return result
        except Cancelled:
            log(f'Request {job["id"][:8]} was cancelled.')
            self._fail(job['id'], 'Cancelled.', True)
        except (Gone, Revoked) as error:
            log(f'Request {job["id"][:8]} ended in Atelier ({error}).')
        except Exception as error:
            log(f'Request {job["id"][:8]} failed: {error}')
            if not isinstance(error, (RuntimeError, ValueError, ServerError)):
                traceback.print_exc()
            self._fail(job['id'], str(error), False)
            if engine is not None and engine.comfy and self.comfy is not None and not self.comfy.alive():
                try:
                    self.comfy.start(lambda m: self.say(m, 'busy'))
                except Exception as restart:
                    log(f'ComfyUI did not start again: {restart}')

    def _fail(self, job: str, error: str, cancelled: bool) -> None:
        try:
            self.api.call('fail', {'job': job, 'error': error, 'cancelled': cancelled}, attempts=4)
        except Exception as failure:
            log(f'Could not tell Atelier: {failure}')

    def make_room(self, engine: Engine) -> None:
        """Frees the GPU for engine when what is left beside it is small: the voices' servers stop and ComfyUI lets go of
        its models (they load again from disk when needed). On a large GPU they stay, so the next request starts sooner."""
        if not self.vram or self.vram - engine.min_mb >= ROOM_MB:
            return
        for other in self.engines.values():
            if other is not engine and isinstance(other, VoiceEngine) and other.alive():
                log(f'Stopping {other.label} to make room for {engine.label}.')
                other.stop()
        if not engine.comfy and self.comfy is not None and self.comfy.alive():
            try:
                self.comfy.post('/free', {'unload_models': True, 'free_memory': True}, timeout=60)
            except Exception as error:
                log(f'ComfyUI did not free its memory ({error}).')

    def upload(self, job: str, path: str, report, kind: str = 'video') -> str:
        """Sends the video, picture or sound in pieces (whole MB, as Atelier stores them); a lost piece is sent again from
        where the server is."""
        size = os.path.getsize(path)
        if self.max_bytes and size > self.max_bytes and kind == 'video':
            raise RuntimeError(f'The video has {size / 1048576:.0f} MB, over this server\'s limit of {self.max_bytes / 1048576:.0f} MB (max_video_mb).')
        answer = self.api.call('upload', {'job': job, 'size': size})
        upload, piece = answer['upload'], int(answer.get('piece') or self.piece)
        piece = max(1 << 20, piece - piece % (1 << 20))
        offset = 0
        with open(path, 'rb') as f:
            while offset < size:
                f.seek(offset)
                data = f.read(piece)
                received = int(self.api.call('chunk', raw=data, query={'job': job, 'upload': upload, 'offset': offset}, timeout=120)['received'])
                if received <= offset:
                    raise RuntimeError('The server did not take the piece of the file.')
                offset = received
                report('uploading', offset, size)
        return upload


def run(url: str, token: str, *, comfy_dir: str | None = None, hf_token: str | None = None, civitai_token: str | None = None,
        shutdown: bool = True, engine: str = 'all', max_jobs: int | None = None, preload: bool = True) -> str:
    """Connects to Atelier and makes its video, picture, sound and 3D requests until the runtime should turn off. Returns
    why it stopped. engine: 'all' (every model the GPU holds), one model's id, or 'fake' (test patterns, tones and shapes,
    with no GPU)."""
    if not url or not token:
        raise SystemExit('Give the Atelier address and the worker token (Colab: the ATELIER_URL and ATELIER_TOKEN secrets).')
    state = State()
    api = Atelier(url, token, state)
    colab = in_colab()
    base = '/content' if colab else os.path.abspath('.')
    if engine == 'fake':
        fakes = [Fake(), FakeImage(), *(FakeSound(key) for key in SOUND_ENGINES), SoundEdit(), *(Fake3d(key) for key in MODEL3D_ENGINES)]
        worker = Worker(api, fakes, comfy=None, downloads=None, workdir=os.path.join(base, 'atelier-work'),
                        shutdown=shutdown, max_jobs=max_jobs, preload=False)
    else:
        engines = [make() for key, make in ENGINES.items() if engine in ('all', key)]
        if not engines:
            raise SystemExit(f'Unknown model {engine}: use all, {", ".join(ENGINES)} or fake.')
        # ComfyUI only when a model runs in it (the voices and the sound editor do without).
        comfy = Comfy(comfy_dir or os.path.join(base, 'ComfyUI')) if any(e.comfy for e in engines) else None
        downloads = Downloads(comfy.models if comfy is not None else os.path.join(base, 'models'), hf_token, civitai_token)
        worker = Worker(api, engines, comfy=comfy, downloads=downloads, workdir=os.path.join(base, 'atelier-work'),
                        shutdown=shutdown, max_jobs=max_jobs, preload=preload)
    why = 'error'
    message = ''
    try:
        why = worker.run()
    except Revoked as error:
        why, message = 'revoked', str(error)
    except WrongGpu as error:
        why, message = 'gpu', str(error)
    except KeyboardInterrupt:
        why = 'stopped'
    except Exception as error:
        why, message = 'error', str(error)
        traceback.print_exc()
    reasons = {'idle': f'No requests for {api.idle_minutes()} minutes.', 'asked': 'Turned off from Atelier.', 'done': 'Done.',
               'revoked': 'The worker token was revoked.', 'unreachable': 'Atelier did not answer for too long.',
               'stopped': 'Stopped in the notebook.', 'gpu': message, 'error': 'Stopped by an error: ' + message}
    log(reasons.get(why, why))
    if why != 'revoked':
        state.set(phase='off', message=reasons.get(why, why)[:300])
        try:
            api.call('bye', {'reason': reasons.get(why, why), 'why': why}, attempts=2, timeout=20)
        except Exception:
            pass
    if worker.comfy is not None:
        worker.comfy.stop()
    if shutdown and colab and why != 'stopped':
        log('Turning the runtime off, so it spends no more credits.')
        try:
            from google.colab import runtime
            runtime.unassign()
        except Exception as error:
            log(f'Could not turn the runtime off ({error}): use Runtime › Disconnect and delete runtime.')
    return why


if __name__ == '__main__':
    import argparse
    parser = argparse.ArgumentParser(description='Atelier\'s GPU worker (videos, pictures, voices, music and 3D models).')
    parser.add_argument('--url', default=os.environ.get('ATELIER_URL', ''))
    parser.add_argument('--token', default=os.environ.get('ATELIER_TOKEN', ''))
    parser.add_argument('--comfy', default=None, help='where ComfyUI is (or goes)')
    parser.add_argument('--engine', default='all', choices=['all', *ENGINES, 'fake'])
    parser.add_argument('--max-jobs', type=int, default=None)
    parser.add_argument('--no-preload', action='store_true')
    parser.add_argument('--keep-runtime', action='store_true', help='do not turn the Colab runtime off at the end')
    a = parser.parse_args()
    print(run(a.url, a.token, comfy_dir=a.comfy, hf_token=os.environ.get('HF_TOKEN'), civitai_token=os.environ.get('CIVITAI_TOKEN'),
              shutdown=not a.keep_runtime, engine=a.engine, max_jobs=a.max_jobs, preload=not a.no_preload))
