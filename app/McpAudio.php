<?php
declare(strict_types=1);
namespace Studio;

/**
 * The Audio section over MCP (Mcp uses this trait): the voice and music models of the account's GPU on Colab, songs and
 * voices made as the page makes them (a song written once in the app's neutral form and put in the form of each model
 * by the server), the helper that writes lyrics and style or prepares a text, the tracks with their versions and albums,
 * sounds brought as files, edits (cuts, fades, volume) as new versions, and covers or posters made with the image models.
 */
trait McpAudio
{
    /** The tools of this trait that wait for a provider, so their answer is streamed (Mcp::isLong). */
    private const AUDIO_LONG = ['improve_audio_prompt', 'make_audio_cover'];

    /** @return list<array> the tools of this trait, after the studio's and before the stories' */
    private static function audioTools(): array
    {
        $f = self::fields();
        $engines = Audio::engines();
        $voices = array_keys(array_filter($engines, fn($e) => $e['mode'] === 'voice'));
        $music = array_keys(array_filter($engines, fn($e) => $e['mode'] === 'music'));
        $write = ['readOnlyHint'=>false,'destructiveHint'=>false,'idempotentHint'=>false,'openWorldHint'=>false];
        $paid = ['readOnlyHint'=>false,'destructiveHint'=>false,'idempotentHint'=>false,'openWorldHint'=>true];
        $same = ['readOnlyHint'=>false,'destructiveHint'=>false,'idempotentHint'=>true,'openWorldHint'=>false];
        $read = ['readOnlyHint'=>true,'destructiveHint'=>false,'idempotentHint'=>true,'openWorldHint'=>false];
        $trackId = ['type'=>'string','pattern'=>'^[a-f0-9]{32}$','description'=>'A track\'s id, from list_audio.'];
        $albumId = ['type'=>'string','pattern'=>'^[a-f0-9]{32}$','description'=>'A music album\'s id, from list_audio (or create_album with music true).'];
        $common = [
            'language'=>['type'=>'string','enum'=>array_keys(Audio::languages()),'description'=>'Language of the words; auto (default) lets the model tell from the text.'],
            'seed'=>['type'=>'integer','minimum'=>0,'description'=>'A seed, to make the same take again. Default: a new one.'],
            'format'=>['type'=>'string','enum'=>Audio::FORMATS,'description'=>'The file: mp3 (default), flac or wav.'],
            'dry_run'=>['type'=>'boolean','description'=>'true: make nothing, and answer with what would go to the model (the song or the text in its form). Default false.'],
        ];
        $song = ['type'=>'object','description'=>'The song in the app\'s neutral form, the same for every model: the server puts it in the form the chosen model reads best (list_audio_models says what each one honors).',
            'properties'=>[
                'title'=>['type'=>'string','maxLength'=>160],
                'style'=>['type'=>'string','maxLength'=>800,'description'=>'Required. Genre, mood, instruments and production, as comma-separated descriptors: "MPB, bossa nova, nostalgic, nylon guitar, upright bass, brushed drums, warm analog mix".'],
                'vocal'=>['type'=>'string','maxLength'=>400,'description'=>'The voice that sings: "warm female vocal, breathy, close to the mic". Not for an instrumental.'],
                'arrangement'=>['type'=>'string','maxLength'=>1000,'description'=>'How it develops: "strings enter in the bridge, the last chorus gets bigger".'],
                'lyrics'=>['type'=>'string','maxLength'=>Music::MAX_LYRICS,'description'=>'Each part under its tag on a line of its own, with a short hint after a dash when it helps: "[Verse 1]\nline\nline\n\n[Chorus - powerful]\nline". '
                    .'Tags: '.implode(', ', Music::TAGS).' (numbered verses: [Verse 2]). Write every repeated chorus out in full. Empty for an instrumental.'],
                'instrumental'=>['type'=>'boolean','description'=>'true: no vocals (models that always sing refuse it).'],
                'bpm'=>['type'=>'integer','minimum'=>30,'maximum'=>300,'description'=>'Tempo. Omit to let the model choose.'],
                'key'=>['type'=>'string','description'=>'Like "A minor", "F# major" or "Bb minor". Omit to let the model choose.'],
                'meter'=>['type'=>'string','enum'=>array_values(Music::METERS),'description'=>'Omit to let the model choose.'],
            ],'required'=>['style']];
        return [
            ['name'=>'list_audio_models','title'=>'List audio models','annotations'=>$read,
                'description'=>'The voice and music models of the account\'s GPU (Colab), with what each is best at, its pros and cons, the smallest GPU it runs on, its license, and what it takes: '
                    .'for a voice, its kinds of voice (preset, design, clone), ready voices, the marks it reads inside the text and its emotions; for music, whether it sings, lengths, tempo and key, qualities and what it does with a track (remix, restyle). '
                    .'Also the languages, the song tags, the keys, and whether the GPU is on now and which. Read it before make_music or make_voice.',
                'inputSchema'=>['type'=>'object','properties'=>['mode'=>['type'=>'string','enum'=>Audio::MODES,'description'=>'Only voice or only music models. Default both.']]]],
            ['name'=>'make_music','title'=>'Make music','annotations'=>$write,
                'description'=>'A song, instrumental or sound effect made by an open music model on the account\'s GPU (Colab notebook), at no cost per song. Only while the notebook is on, which can\'t be done from here: until then the request waits in line. '
                    .'Returns at once with the request id; check_requests (with wait_seconds) shows when it is ready and get_audio gives the file. Write the song once in the neutral form below: the server puts the lyrics and the description in the form of the chosen model (dry_run shows it). '
                    .'version_of makes a new version of a track (in its tree, with its cover); start_from with operation remix (ACE-Step: a new take keeping the outline) or restyle (YuE2: its melody sung in a new style) starts from a track. improve_audio_prompt writes or revises lyrics and style.',
                'inputSchema'=>['type'=>'object','properties'=>[
                    'model'=>['type'=>'string','enum'=>$music,'description'=>'Default '.$music[0].'. See list_audio_models.'],
                    'song'=>$song,
                    'seconds'=>['type'=>'number','minimum'=>1,'maximum'=>600,'description'=>'Length; each model has its range (list_audio_models). Default the model\'s.'],
                    'quality'=>['type'=>'string','description'=>'One of the model\'s qualities (list_audio_models). Default the model\'s.'],
                    'version_of'=>$trackId + ['description'=>'Make a new version of this track: changed lyrics, style or model, in its tree of versions.'],
                    'start_from'=>$trackId + ['description'=>'A track of the library to start from, with operation.'],
                    'operation'=>['type'=>'string','enum'=>['remix','restyle'],'description'=>'With start_from: remix (ACE-Step) or restyle (YuE2).'],
                    'strength'=>['type'=>'number','minimum'=>0.1,'maximum'=>0.95,'description'=>'remix only: how much it changes (default 0.6).'],
                    'album_id'=>$albumId + ['description'=>'Put the new song in this music album.'],
                    'label'=>['type'=>'string','maxLength'=>200,'description'=>'With version_of: what changed, shown in the tree.'],
                ] + $common,'required'=>['song']]],
            ['name'=>'make_voice','title'=>'Make voice','annotations'=>$write,
                'description'=>'Speech made by an open voice model on the account\'s GPU (Colab notebook), at no cost: one of the model\'s ready voices, a voice described in words, or a voice cloned from a track of the library. '
                    .'Clone only the person\'s own voice or one whose owner allowed it: consent must be true, and say so to the person. Only while the notebook is on (it can\'t be turned on from here): until then it waits in line. '
                    .'Returns at once with the request id; check_requests shows when it is ready and get_audio gives the file. The server puts the direction and emotion where the model reads them (dry_run shows it).',
                'inputSchema'=>['type'=>'object','properties'=>[
                    'model'=>['type'=>'string','enum'=>$voices,'description'=>'Default '.$voices[0].'. See list_audio_models.'],
                    'text'=>['type'=>'string','maxLength'=>Audio::MAX_TEXT,'description'=>'What is said, with the model\'s marks where they go (list_audio_models lists them: <|sfx:laughter|> for Higgs, [whispers] for Fish).'],
                    'voice'=>['type'=>'string','enum'=>Audio::VOICES,'description'=>'preset (a ready voice), design (described in words) or clone. Default the model\'s first kind.'],
                    'preset'=>['type'=>'string','description'=>'With voice preset: one of the model\'s ready voices (list_audio_models).'],
                    'design'=>['type'=>'string','maxLength'=>600,'description'=>'With voice design: who speaks, age, timbre, accent.'],
                    'clone_from'=>$trackId + ['description'=>'With voice clone: the track with the voice (10 to 30 seconds is best).'],
                    'transcript'=>['type'=>'string','maxLength'=>Audio::MAX_TEXT,'description'=>'With clone_from: exactly what that recording says (some models need it; kept with the track for next time).'],
                    'consent'=>['type'=>'boolean','description'=>'With voice clone: true only when the person said the voice is theirs or its owner allowed it.'],
                    'direction'=>['type'=>'string','maxLength'=>400,'description'=>'How it is spoken: "tired, almost whispering, late at night". Read by VoxCPM2 (in parentheses), Qwen3-TTS (as an instruction, not with a cloned voice) and Fish Audio Drama 3 (as a cue); Higgs Audio v3 and ZONOS3-Mini ignore it: use their tags in the text, or emotion, delivery and speed.'],
                    'emotion'=>['type'=>'string','description'=>'One of the model\'s emotions (list_audio_models), or omit.'],
                    'emotion_strength'=>['type'=>'number','minimum'=>0.5,'maximum'=>2.5,'description'=>'ZONOS3 only: how strong (default 1.5).'],
                    'delivery'=>['type'=>'string','enum'=>['','whisper','loud','sing']],
                    'speed'=>['type'=>'string','enum'=>Audio::SPEEDS],
                    'title'=>['type'=>'string','maxLength'=>160],
                    'version_of'=>$trackId + ['description'=>'Make a new version of this voice track (changed text, voice or model), in its tree of versions.'],
                    'label'=>['type'=>'string','maxLength'=>200,'description'=>'With version_of: what changed.'],
                    'album_id'=>$albumId,
                ] + $common,'required'=>['text']]],
            ['name'=>'improve_audio_prompt','title'=>'Write lyrics or speech','annotations'=>['readOnlyHint'=>true,'destructiveHint'=>false,'idempotentHint'=>false,'openWorldHint'=>true],
                'description'=>'The Audio section\'s helper: Claude, GPT or Gemini (with the account\'s key; a few cents) writes or revises a song (title, style, vocals, arrangement, lyrics with tags, tempo, key) for the chosen music model, '
                    .'or prepares a text for a voice model (numbers spelled out, the model\'s marks placed, a direction). Returns the song or text, to pass to make_music or make_voice; nothing is made.',
                'inputSchema'=>['type'=>'object','properties'=>[
                    'mode'=>['type'=>'string','enum'=>Audio::MODES],
                    'model'=>['type'=>'string','enum'=>array_keys($engines),'description'=>'The model it is for (default the first of the mode).'],
                    'request'=>['type'=>'string','maxLength'=>4000,'description'=>'What it is about, or what to change: "a samba about the tide coming in", "a sadder second verse".'],
                    'song'=>['type'=>'object','description'=>'music: the current song to revise (same fields as make_music), if any.'],
                    'seconds'=>['type'=>'number','minimum'=>1,'maximum'=>600],
                    'text'=>['type'=>'string','maxLength'=>Audio::MAX_TEXT,'description'=>'voice: the current text.'],
                    'language'=>$common['language'],
                    'provider'=>['type'=>'string','enum'=>['claude','gpt','gemini'],'description'=>'Default: the first with a key, in that order.'],
                ],'required'=>['mode']]],
            ['name'=>'list_audio','title'=>'List audio','annotations'=>$read,
                'description'=>'The tracks of the Audio section (voices, songs, sounds brought from files), newest first, one per song or voice (its newest version) unless all_versions, and the music albums. '
                    .'Each track: id, title, kind, model, length, versions, albums, whether it has lyrics. get_audio gives one with its file.',
                'inputSchema'=>['type'=>'object','properties'=>[
                    'kind'=>['type'=>'string','enum'=>['all','voice','music'],'description'=>'Default all.'],
                    'album_id'=>$albumId + ['description'=>'Only the tracks of this music album.'],
                    'all_versions'=>['type'=>'boolean','description'=>'Every version, not only the newest of each song. Default false.'],
                    'trash'=>['type'=>'boolean','description'=>'The trashed tracks instead. Default false.'],
                    'query'=>['type'=>'string','maxLength'=>200,'description'=>'Words in the title, style or text.'],
                ]]],
            ['name'=>'get_audio','title'=>'Get audio','annotations'=>$read,
                'description'=>'One track: how it was made (model, song or text, voice), what went to the model, the words it says, its versions as a tree, its albums, its cover, and a download link for the file (valid for 24 hours).',
                'inputSchema'=>['type'=>'object','properties'=>['track_id'=>$trackId,'include_cover'=>['type'=>'boolean','description'=>'Show the cover picture too. Default true.']],'required'=>['track_id']]],
            ['name'=>'import_audio','title'=>'Import audio','annotations'=>$write,
                'description'=>'Brings a sound file into the Audio section as a track: a voice to clone (the person\'s own, or with permission), a song to remix or restyle, or any sound to keep. MP3, WAV, FLAC, OGG or M4A, up to '.intdiv(Audio::MAX_BYTES, 1048576).' MB.',
                'inputSchema'=>['type'=>'object','properties'=>[
                    'data'=>['type'=>'string','description'=>'The file as a data URL (data:audio/mpeg;base64,...) or plain base64.'],
                    'name'=>['type'=>'string','maxLength'=>160,'description'=>'Its title.'],
                    'kind'=>['type'=>'string','enum'=>Audio::MODES,'description'=>'voice or music, if it is one.'],
                    'transcript'=>['type'=>'string','maxLength'=>Audio::MAX_TEXT,'description'=>'For a voice: exactly what it says (some models need it to clone it).'],
                    'album_id'=>$albumId,
                    'version_of'=>$trackId + ['description'=>'It is a new version of this track (edited elsewhere).'],
                    'duration_seconds'=>['type'=>'number','minimum'=>0.1,'description'=>'Its length, only when the file doesn\'t say (the server reads it from the file).'],
                ],'required'=>['data']]],
            ['name'=>'update_audio','title'=>'Update audio','annotations'=>$same,
                'description'=>'Renames a track, or saves the words it says (what a model that clones its voice may need).',
                'inputSchema'=>['type'=>'object','properties'=>['track_id'=>$trackId,'title'=>['type'=>'string','maxLength'=>160],'transcript'=>['type'=>'string','maxLength'=>Audio::MAX_TEXT]],'required'=>['track_id']]],
            ['name'=>'edit_audio','title'=>'Edit audio','annotations'=>$write,
                'description'=>'Cuts, fades and volume of a track, as the page\'s sound editor does, saved as a new version (the original stays): keep only a stretch or cut it out, fade in or out, change the volume or normalize. '
                    .'Made by the GPU notebook with ffmpeg in seconds, so only while it is on (it waits in line until then). Returns the request id; check_requests shows when it is ready.',
                'inputSchema'=>['type'=>'object','properties'=>[
                    'track_id'=>$trackId,
                    'cut'=>['type'=>'string','enum'=>Jobs::EDIT_CUTS,'description'=>'keep: only from start to end; remove: that stretch cut out; none (default): the whole track.'],
                    'start'=>['type'=>'number','minimum'=>0,'description'=>'Seconds, with cut.'],
                    'end'=>['type'=>'number','minimum'=>0,'description'=>'Seconds, with cut.'],
                    'fade_in'=>['type'=>'number','minimum'=>0,'maximum'=>20,'description'=>'Seconds of fade in at the start.'],
                    'fade_out'=>['type'=>'number','minimum'=>0,'maximum'=>20,'description'=>'Seconds of fade out at the end.'],
                    'gain_db'=>['type'=>'number','minimum'=>-24,'maximum'=>24,'description'=>'Volume change in dB.'],
                    'normalize'=>['type'=>'boolean','description'=>'As loud as it can be without distorting (instead of gain_db).'],
                    'label'=>['type'=>'string','maxLength'=>200,'description'=>'What changed (default: written from the edits).'],
                ],'required'=>['track_id']]],
            ['name'=>'make_audio_cover','title'=>'Make audio cover','annotations'=>$paid,
                'description'=>'A cover (square) or poster (2:3) for a track or a music album, made by the image models from its title, style and lyrics (the account\'s image credits, like generate_image). '
                    .'The first picture becomes the cover; all of them stay in the album Music covers. Waits for the pictures and returns them.',
                'inputSchema'=>['type'=>'object','properties'=>[
                    'track_id'=>$trackId,'album_id'=>$albumId,
                    'shape'=>['type'=>'string','enum'=>['cover','poster'],'description'=>'Default cover.'],
                    'prompt'=>['type'=>'string','maxLength'=>32000,'description'=>'The picture to make. Default: the app\'s, from the track or album (get_audio shows it as cover_prompt).'],
                    'model'=>$f['model'],'quality'=>$f['quality'],'n'=>$f['n'],
                ]]],
            ['name'=>'set_audio_cover','title'=>'Set audio cover','annotations'=>$same,
                'description'=>'Uses a picture of the library as the cover of a track or a music album, or, without image_id, goes back to the plain cover (a track) or the newest track\'s (an album).',
                'inputSchema'=>['type'=>'object','properties'=>['track_id'=>$trackId,'album_id'=>$albumId,'image_id'=>$f['imageId']]]],
        ];
    }

    /** One of this trait's tools, or null when the name is not one of them. */
    private function audioCall(string $name, array $args, ?\Closure $keepalive): ?array
    {
        return match ($name) {
            'list_audio_models' => $this->audioModels($args),
            'make_music' => $this->makeSound('music', $args),
            'make_voice' => $this->makeSound('voice', $args),
            'improve_audio_prompt' => $this->improveAudioPrompt($args),
            'list_audio' => $this->listAudio($args),
            'get_audio' => $this->getAudio($args),
            'import_audio' => $this->importAudio($args),
            'update_audio' => $this->updateAudio($args),
            'edit_audio' => $this->editAudio($args),
            'make_audio_cover' => $this->makeAudioCover($args, $keepalive),
            'set_audio_cover' => $this->setAudioCover($args),
            default => null,
        };
    }

    private function audioModels(array $args): array
    {
        $mode = $args['mode'] ?? null;
        if ($mode !== null && !in_array($mode, Audio::MODES, true)) throw new HttpError(422, 'mode must be voice or music.');
        $shown = Audio::shown(); $models = [];
        foreach ($shown['engines'] as $id => $e) {
            if ($mode !== null && $e['mode'] !== $mode) continue;
            $m = ['id'=>$id,'kind'=>$e['mode'],'name'=>$e['label'],'best_at'=>$e['best'],'pros'=>$e['pros'],'cons'=>$e['cons'],'smallest_gpu'=>$e['gpu'],'gpu_memory_gb'=>round($e['gpu_mb'] / 1024),
                'download_gb'=>$e['download_gb'],'license'=>$e['license'],'languages'=>$e['languages']];
            if ($e['mode'] === 'voice') $m += ['voices'=>$e['voices'],'ready_voices'=>$e['presets'],'clone_needs_transcript'=>$e['transcript'],'max_characters'=>$e['max_chars'],
                'direction'=>['tags'=>'marks inside the text (emotion, style, sound effects, prosody); no direction in words','parens'=>'a description in parentheses before the text',
                    'instruct'=>'an instruction apart from the text (not with a cloned voice)','brackets'=>'cues in brackets anywhere in the text','controls'=>'emotion and delivery as controls with a strength; no direction in words'][$e['direction']] ?? $e['direction']]
                + (isset($e['tags']) ? ['marks'=>$e['tags']] : []) + (isset($e['emotions']) ? ['emotions'=>$e['emotions']] : []);
            else $m += ['sings'=>$e['lyrics'],'instrumental'=>$e['instrumental'],'seconds'=>$e['seconds'],'default_seconds'=>$e['default_seconds'],'tempo_and_key'=>$e['bpm'] && $e['key'],
                'with_a_track'=>array_values(array_intersect($e['ops'], ['remix','restyle'])),'qualities'=>$e['qualities'],'default_quality'=>$e['default_quality']]
                + (isset($e['quality_gpu']) ? ['quality_gpu'=>$e['quality_gpu']] : []);
            $models[] = $m;
        }
        $gpu = $this->gpuState();
        return self::answer(['models'=>$models,'languages'=>$shown['languages'],'song_tags'=>$shown['tags'],'keys'=>$shown['keys'],'meters'=>array_values($shown['meters']),'formats'=>$shown['formats'],
            'gpu'=>['on'=>$gpu['on'],'name'=>$gpu['worker']['gpu'] ?? null,'memory_gb'=>isset($gpu['worker']['vram_gb']) && is_numeric($gpu['worker']['vram_gb']) ? round($gpu['worker']['vram_gb'] / 1024) : null,'note'=>$gpu['note']],
            'note'=>'A request waits for a GPU that holds its model: one that needs more memory than the GPU on now waits for a larger one (in Colab: Runtime › Change runtime type). T4 and L4 are fine for most voices and songs.']);
    }

    /** A track id given under $name, of a track that is not in the trash; null when not given. */
    private function trackArg(array $args, string $name): ?string
    {
        if (!isset($args[$name])) return null;
        $track = $this->vault->audio(self::imageId($args, $name), $this->key);
        if ($track['deleted'] !== null) throw new HttpError(404, "$name is in the trash.");
        return $track['id'];
    }

    /** A music album id given under album_id; null when not given. */
    private function musicAlbum(array $args): ?string
    {
        if (!isset($args['album_id'])) return null;
        $id = self::imageId($args, 'album_id');
        if (($this->vault->albumOrigin($id, $this->key)['kind'] ?? null) !== 'music') throw new HttpError(422, 'album_id must be a music album (list_audio lists them; create_album with music true makes one).');
        return $id;
    }

    /** make_music and make_voice: the request as the page's window sends it (audio-create), or only what would go to the model. */
    private function makeSound(string $mode, array $args): array
    {
        $input = ['mode'=>$mode,'engine'=>$args['model'] ?? Audio::defaultEngine($mode)];
        foreach (['language','seed','format'] as $name) if (isset($args[$name])) $input[$name] = $args[$name];
        if ($mode === 'music') {
            if (!is_array($args['song'] ?? null)) throw new HttpError(422, 'song must be an object with at least style.');
            $input['song'] = $args['song'];
            foreach (['seconds','quality','strength'] as $name) if (isset($args[$name])) $input[$name] = $args[$name];
            $source = $this->trackArg($args, 'start_from');
            $op = $args['operation'] ?? null;
            if (($source === null) !== ($op === null)) throw new HttpError(422, 'start_from and operation go together: the track to start from, and remix or restyle.');
            if ($source !== null) { if (!in_array($op, ['remix','restyle'], true)) throw new HttpError(422, 'operation must be remix or restyle.'); $input['source_id'] = $source; $input['op'] = $op; }
            $input['title'] = (string)($args['song']['title'] ?? '');
        } else {
            $input['text'] = (string)self::text($args, 'text', Audio::MAX_TEXT, true);
            foreach (['voice','preset','design','direction','emotion','emotion_strength','delivery','speed','title'] as $name) if (isset($args[$name])) $input[$name] = $args[$name];
            $voice = $this->trackArg($args, 'clone_from');
            if ($voice !== null) { $input['voice'] = 'clone'; $input['voice_id'] = $voice; $input['consent'] = ($args['consent'] ?? false) === true; if (isset($args['transcript'])) $input['transcript'] = $args['transcript']; }
        }
        $parent = $this->trackArg($args, 'version_of');
        if ($parent !== null) { $input['parent_id'] = $parent; if (isset($args['label'])) $input['label'] = (string)self::text($args, 'label', 200); }
        $album = $this->musicAlbum($args);
        if ($album !== null) $input['album'] = $album;
        if (($args['dry_run'] ?? false) === true) {
            $media = array_merge(isset($input['voice_id']) ? [['role'=>'voice']] : [], isset($input['source_id']) ? [['role'=>'source']] : []);
            $prepared = Audio::prepare(Audio::options(($mode === 'voice' && isset($input['voice_id']) ? ['consent'=>true] : []) + $input, $media))['prepared'];
            return self::answer(['dry_run'=>true,'model'=>$input['engine'],'sent'=>$prepared['shown'] ?? ($prepared['text'] ?? ''),'prepared'=>$prepared,
                'note'=>'Nothing was made. This is what the model would get; call again without dry_run to make it.']);
        }
        $created = $this->jobs->createAudio(['id'=>bin2hex(random_bytes(16))] + $input, $this->key);
        return $this->gpuAnswer($created[0], $mode === 'music' ? 'song' : 'voice');
    }

    /** The answer to a request for the GPU: its row, whether the GPU is on and what to do next. */
    private function gpuAnswer(array $job, string $what): array
    {
        $on = $this->gpuOn();
        return self::answer(['request'=>$this->requestRow($job),'gpu_on'=>$on,
            'note'=>$on ? "The GPU is on: the $what is made in a moment (minutes the first time, while the model downloads). check_requests with this request id and wait_seconds shows when it is ready; get_audio then gives the file."
                : "Waiting for the GPU: the $what is made once the person starts the notebook in Colab (Settings › GPU). It can't be started from here. check_requests shows when it is ready."]);
    }

    private function improveAudioPrompt(array $args): array
    {
        $mode = $args['mode'] ?? null;
        if (!in_array($mode, Audio::MODES, true)) throw new HttpError(422, 'mode must be voice or music.');
        if (function_exists('set_time_limit')) @set_time_limit(150);
        $input = ['mode'=>$mode,'engine'=>$args['model'] ?? Audio::defaultEngine($mode),'request'=>(string)self::text($args, 'request', 4000)];
        foreach (['provider','language','seconds','song','text'] as $name) if (isset($args[$name])) $input[$name] = $args[$name];
        $out = (new MusicPrompt($this->vault))->write($input, $this->key);
        $answer = $mode === 'music' ? ['song'=>$out['song'] ?? null] + (isset($out['plan']) ? ['plan'=>$out['plan']] : []) + (isset($out['seconds']) ? ['seconds'=>$out['seconds']] : [])
            : ['text'=>$out['text'] ?? '','direction'=>$out['direction'] ?? ''];
        return self::answer($answer + ['by'=>$out['model'],'cost_usd'=>round((float)$out['cost'], 4),
            'note'=>$mode === 'music' ? 'Pass this song to make_music with the same model.' : 'Pass this text and direction to make_voice with the same model.']);
    }

    private function listAudio(array $args): array
    {
        $kind = $args['kind'] ?? 'all';
        if (!in_array($kind, ['all','voice','music'], true)) throw new HttpError(422, 'kind must be all, voice or music.');
        $album = $this->musicAlbum($args);
        $query = mb_strtolower((string)self::text($args, 'query', 200));
        $tracks = $this->vault->tracks($this->key, ($args['trash'] ?? false) === true);
        $tracks = array_values(array_filter($tracks, fn($t) => ($kind === 'all' || $t['mode'] === $kind) && ($album === null || in_array($album, $t['albums'], true))
            && ($query === '' || str_contains(mb_strtolower($t['title'].' '.$t['style'].' '.$t['text'].' '.($t['label'] ?? '')), $query))));
        if (($args['all_versions'] ?? false) !== true && $album === null && ($args['trash'] ?? false) !== true) {
            $newest = [];
            foreach ($tracks as $t) if (!isset($newest[$t['root']]) || $t['created'] > $newest[$t['root']]['created']) $newest[$t['root']] = $t;
            $tracks = array_values($newest);
        }
        usort($tracks, fn($a, $b) => $b['created'] <=> $a['created']);
        $engines = Audio::engines();
        $rows = array_map(fn($t) => ['id'=>$t['id'],'title'=>$t['title'],'kind'=>$t['mode'] ?? 'sound','model'=>$engines[$t['engine'] ?? '']['label'] ?? null,'operation'=>$t['operation'],
            'label'=>$t['label'],'seconds'=>round($t['duration'], 1),'versions'=>$t['versions'],'version_of'=>$t['parent'],'albums'=>$t['albums'],'has_lyrics'=>$t['lyrics'],
            'favorite'=>$t['favorite'],'created'=>gmdate('c', $t['created'])] + ($t['style'] !== '' ? ['style'=>$t['style']] : []) + ($t['text'] !== '' && $t['mode'] !== 'music' ? ['text'=>$t['text']] : []), array_slice($tracks, 0, 200));
        $albums = array_map(fn($a) => ['id'=>$a['id'],'name'=>$a['name'],'tracks'=>$a['count'],'cover_id'=>$a['cover']],
            array_values(array_filter($this->vault->albums($this->key), fn($a) => $a['kind'] === 'music')));
        return self::answer(['tracks'=>$rows,'total'=>count($tracks),'music_albums'=>$albums]);
    }

    private function getAudio(array $args): array
    {
        $tr = $this->vault->audio(self::imageId($args, 'track_id'), $this->key);
        $o = is_array($tr['options'] ?? null) ? $tr['options'] : [];
        $engine = Audio::engine((string)($tr['engine'] ?? ''));
        $out = $this->describe($tr, false) + ['kind'=>$tr['mode'] ?? 'sound','model'=>$engine['label'] ?? null,'model_id'=>$tr['engine'] ?? null,'label'=>$tr['label'] ?? null,
            'seconds'=>round((float)$tr['duration'], 3),'sample_rate'=>$tr['sample_rate'] ?? null,'channels'=>$tr['channels'] ?? null,'size_bytes'=>(int)($tr['size'] ?? 0),
            'favorite'=>(bool)$tr['favorite'],'trashed'=>$tr['deleted'] !== null,'made'=>$tr['made'] ?? null];
        if (is_array($o['song'] ?? null)) $out['song'] = $o['song'];
        if (($tr['mode'] ?? null) === 'voice' && isset($o['text'])) $out['voice'] = array_intersect_key($o, array_flip(['text','voice','preset','design','direction','emotion','delivery','speed','language']));
        foreach (['seconds','quality','language','seed'] as $name) if (isset($o[$name]) && $tr['mode'] === 'music') $out['request'][$name] = $o[$name];
        if (($tr['transcript'] ?? '') !== '') $out['transcript'] = $tr['transcript'];
        if (is_string($tr['sent'] ?? null)) $out['sent_to_model'] = $tr['sent'];
        if (is_string($tr['voice_of'] ?? null)) $out['voice_cloned_from'] = $tr['voice_of'];
        if ($tr['deleted'] === null) {
            $out['versions'] = array_map(fn($n) => ['id'=>$n['id'],'version_of'=>$n['parent'],'operation'=>$n['operation'],'label'=>$n['label'],'title'=>$n['title'] ?? null,'created'=>gmdate('c', $n['created'])],
                $this->vault->lineage($tr['id'], $this->key)['nodes']);
            $out['albums'] = array_values(array_filter(array_map(fn($t) => $t['id'] === $tr['id'] ? $t['albums'] : null, $this->vault->tracks($this->key))))[0] ?? [];
        }
        $out['cover'] = ['chosen_image_id'=>$tr['cover_image'] ?? null,'cover_prompt'=>Audio::coverPrompt($tr, 'cover'),'poster_prompt'=>Audio::coverPrompt($tr, 'poster')];
        $content = [['type'=>'text','text'=>self::json($out)]];
        if (($args['include_cover'] ?? true) !== false) { try { $content[] = $this->preview($tr); } catch (HttpError) { /* no cover */ } }
        return ['content'=>$content];
    }

    private function importAudio(array $args): array
    {
        $data = $args['data'] ?? null;
        if (!is_string($data) || $data === '') throw new HttpError(422, 'data must be the sound as a data URL or base64.');
        if (str_starts_with($data, 'data:')) { $comma = strpos($data, ','); $data = $comma === false ? '' : substr($data, $comma + 1); }
        $bytes = base64_decode(preg_replace('/\s+/', '', $data) ?? '', true);
        if ($bytes === false || $bytes === '') throw new HttpError(422, 'data is not base64.');
        if (strlen($bytes) > Audio::MAX_BYTES) throw new HttpError(413, 'The sound is over '.intdiv(Audio::MAX_BYTES, 1048576).' MB.');
        if (Audio::type(substr($bytes, 0, 16)) === null) throw new HttpError(415, 'Use an MP3, WAV, FLAC, OGG or M4A file.');
        $info = Audio::probe($bytes);
        if ($info['duration'] === null) {
            $given = $args['duration_seconds'] ?? null;
            if (!is_int($given) && !is_float($given)) throw new HttpError(422, 'The file doesn\'t say how long it is: give duration_seconds.');
            $info['duration'] = (float)$given;
        }
        $album = $this->musicAlbum($args); $parent = $this->trackArg($args, 'version_of');
        $kind = $args['kind'] ?? null;
        if ($kind !== null && !in_array($kind, Audio::MODES, true)) throw new HttpError(422, 'kind must be voice or music.');
        $upload = $this->vault->uploadBytes($bytes, $this->key, Audio::MAX_BYTES);
        $track = $this->vault->importAudio(['id'=>$upload,'name'=>(string)self::text($args, 'name', 160) ?: 'Sound','duration'=>$info['duration'],'sample_rate'=>$info['sample_rate'],'channels'=>$info['channels'],
            'mode'=>$kind,'transcript'=>(string)($args['transcript'] ?? ''),'album'=>$album,'parent_id'=>$parent], $this->key);
        return self::answer($this->describe($track) + ['seconds'=>round((float)$track['duration'], 3),'note'=>'In the Audio section now. make_voice with clone_from (with consent) clones its voice; make_music with start_from remixes it.']);
    }

    private function updateAudio(array $args): array
    {
        $title = isset($args['title']) ? (string)self::text($args, 'title', 160) : null;
        $transcript = isset($args['transcript']) ? (is_string($args['transcript']) ? $args['transcript'] : throw new HttpError(422, 'transcript must be text.')) : null;
        if ($title === null && $transcript === null) throw new HttpError(422, 'Give title or transcript.');
        $track = $this->vault->updateAudio(self::imageId($args, 'track_id'), $title, $transcript, $this->key);
        return self::answer(['track_id'=>$track['id'],'title'=>$track['title'],'transcript'=>$track['transcript'] ?? '']);
    }

    private function editAudio(array $args): array
    {
        $edit = array_intersect_key($args, array_flip(['cut','start','end','fade_in','fade_out','gain_db','normalize']));
        $created = $this->jobs->createAudioEdit(['id'=>bin2hex(random_bytes(16)),'track_id'=>self::imageId($args, 'track_id'),'edit'=>$edit,'label'=>$args['label'] ?? ''], $this->key);
        return $this->gpuAnswer($created[0], 'edit');
    }

    /** The track or the music album a cover is for (track_id or album_id). */
    private function coverFor(array $args): array
    {
        if (isset($args['track_id']) === isset($args['album_id'])) throw new HttpError(422, 'Give track_id or album_id.');
        if (isset($args['track_id'])) return ['track'=>$this->vault->audio(self::imageId($args, 'track_id'), $this->key)];
        $id = $this->musicAlbum($args);
        $found = array_values(array_filter($this->vault->albums($this->key), fn($a) => $a['id'] === $id))[0];
        return ['album'=>$found];
    }

    private function makeAudioCover(array $args, ?\Closure $keepalive): array
    {
        $for = $this->coverFor($args);
        $shape = $args['shape'] ?? 'cover';
        if (!in_array($shape, ['cover','poster'], true)) throw new HttpError(422, 'shape must be cover or poster.');
        $prompt = self::text($args, 'prompt', 32000);
        if ($prompt === null) {
            if (isset($for['track'])) $prompt = Audio::coverPrompt($for['track'], $shape);
            else $prompt = Audio::albumPrompt($for['album']['name'], array_values(array_filter($this->vault->tracks($this->key), fn($t) => in_array($for['album']['id'], $t['albums'], true))), $shape);
        }
        $options = $this->options(array_intersect_key($args, array_flip(['model','quality','n'])) + ['size'=>$shape === 'poster' ? '1024x1536' : '1024x1024']);
        $created = $this->jobs->create(['id'=>bin2hex(random_bytes(16)),'prompt'=>$prompt,'options'=>$options,'references'=>[],'typed'=>'',
            'cover_for'=>isset($for['track']) ? ['track'=>$for['track']['id']] : ['album'=>$for['album']['id']],'label'=>$shape === 'poster' ? 'Poster' : 'Cover'], $this->key);
        return $this->finish($created, $keepalive);
    }

    private function setAudioCover(array $args): array
    {
        $for = $this->coverFor($args);
        $image = isset($args['image_id']) ? self::imageId($args, 'image_id') : null;
        if (isset($for['album'])) { $this->vault->setAlbumArt($for['album']['id'], $image, $this->key); return self::answer(['album_id'=>$for['album']['id'],'cover_image_id'=>$image]); }
        $track = $this->vault->setAudioCover($for['track']['id'], $image, $this->key);
        return self::answer(['track_id'=>$track['id'],'cover_image_id'=>$track['cover_image'] ?? null,'note'=>$image === null ? 'Back to a plain cover.' : 'The picture is the track\'s cover now; its new versions keep it.']);
    }
}
