<?php
declare(strict_types=1);
namespace Studio;

/**
 * Voices and music with open models on the account's GPU worker (Gpu: a notebook on Google Colab), for the Audio
 * section. Nothing here calls a model: a request waits in line (runner 'gpu', kind 'audio') until the worker takes it
 * (Jobs::claimGpu), and the worker sends the sound back to the library, where it is a track (Vault: kind 'audio').
 *
 * Several models of each kind, so the person picks the one that fits: each one says what it is best at, its pros and
 * cons, the smallest Colab GPU it runs on and its license. A song is written once, in one neutral form (Music), and
 * put in the form each music model reads best when the worker takes it, so changing the model never asks for another
 * lyric. A voice can be one of the model's own, one described in words, or cloned from a track of the library, which
 * the person must confirm is their own voice or one they have permission to use (Colab forbids deepfakes).
 */
final class Audio
{
    public const MODES = ['voice', 'music'];
    /** The most a track may weigh: made on the GPU or brought from the device. */
    public const MAX_BYTES = 300 * 1048576;
    /** The longest text one voice request reads. */
    public const MAX_TEXT = 5000;
    /** File formats the worker saves a track in. */
    public const FORMATS = ['mp3', 'flac', 'wav'];
    /** How a voice comes: the model's own (preset), described in words (design), or cloned from a track (clone). */
    public const VOICES = ['preset', 'design', 'clone'];
    /** What a music request does with a track of the library: a version with changes, a remix of its sound, its melody in a new style. */
    public const OPS = ['new', 'version', 'remix', 'restyle'];
    /** Speeds a voice can be asked at. */
    public const SPEEDS = ['slow', 'normal', 'fast'];

    /**
     * Languages a voice or a song can be in, by code: the ones the models know best come first. 'auto': the model
     * reads it from the text.
     */
    public static function languages(): array
    {
        return ['auto'=>t('Automatic, from the text'), 'pt'=>t('Portuguese'), 'en'=>t('English'), 'es'=>t('Spanish'), 'fr'=>t('French'), 'it'=>t('Italian'),
            'de'=>t('German'), 'ja'=>t('Japanese'), 'ko'=>t('Korean'), 'zh'=>t('Chinese'), 'ru'=>t('Russian')];
    }

    /**
     * The models, by id. Every one: mode (voice or music), label, best (what it is best at), pros, cons, gpu (the
     * smallest Colab GPU it runs on, the memory and compute capability the worker checks), license, languages (codes it
     * is known to handle; others may work). Voice models: voices (preset, design, clone), presets, transcript (whether a
     * clone needs the words of its reference), direction (how the way of speaking is asked: tags in the text, an
     * instruction, a description in parentheses, emotion controls), tags (the marks it reads inside the text) and
     * emotions. Music models: lyrics (whether it sings), instrumental, seconds, ops, bpm and key (whether they are
     * honored), qualities, categories.
     */
    public static function engines(): array
    {
        $gpu = static fn(string $name, int $mb, int $sm) => ['name'=>$name, 'min_mb'=>$mb, 'min_sm'=>$sm];
        $t4 = $gpu('T4', 14000, 75); $l4 = $gpu('L4', 20000, 80); $a100 = $gpu('A100 80 GB', 70000, 80);
        $common = ['pt','en','es','fr','it','de','ja','ko','zh','ru'];
        return [
            // Voices -------------------------------------------------------------------------------------------------
            'higgs-v3'=>['mode'=>'voice', 'label'=>'Higgs Audio v3 (4B)', 'gpu'=>$l4, 'download_gb'=>9,
                'best'=>t('The most expressive voice: emotions, whispers, laughs and sighs marked in the text, in Portuguese too.'),
                'pros'=>[t('Very natural intonation, with emotions and sounds placed exactly where they go'), t('Clones a voice and its way of speaking from a few seconds, with the words it says')],
                'cons'=>[t('Needs an L4 or larger'), t('License for personal and creator use; selling it as a service needs Boson AI\'s permission')],
                'license'=>t('Boson Higgs Audio license: free for personal use and for creators under the Creator Use Grant; not for services offered to others without permission.'),
                'languages'=>$common, 'voices'=>['preset', 'clone'], 'presets'=>['default'=>t('The model\'s own voice')], 'transcript'=>true, 'direction'=>'tags',
                'tags'=>['emotion'=>['elation','amusement','enthusiasm','determination','pride','contentment','affection','relief','contemplation','confusion','surprise','awe','longing','arousal','anger','fear','disgust','bitterness','sadness','shame','helplessness'],
                    'style'=>['singing','shouting','whispering'], 'sfx'=>['laughter','sigh','cough','crying','humming','sniff','sneeze','screaming'],
                    'prosody'=>['speed_very_slow','speed_slow','speed_fast','speed_very_fast','pause','long_pause','pitch_low','pitch_high','expressive_high','expressive_low']],
                'max_chars'=>3000],
            'voxcpm2'=>['mode'=>'voice', 'label'=>'VoxCPM2 (2B)', 'gpu'=>$t4, 'download_gb'=>5,
                'best'=>t('Clones the voice and the style of speaking together, and runs on the cheapest GPU.'),
                'pros'=>[t('Runs on a T4'), t('Copies the timbre and the way of speaking of the reference'), t('Describes a new voice in words'), t('Apache 2.0: free use, commercial too')],
                'cons'=>[t('Fewer marks of emotion inside the text than Higgs'), t('Portuguese less tested than English and Chinese')],
                'license'=>t('Apache 2.0: free use, commercial too.'),
                'languages'=>$common, 'voices'=>['design', 'clone'], 'presets'=>[], 'transcript'=>false, 'direction'=>'parens', 'max_chars'=>3000],
            'qwen3-tts'=>['mode'=>'voice', 'label'=>'Qwen3-TTS (1.7B)', 'gpu'=>$t4, 'download_gb'=>4,
                'best'=>t('Ready voices you direct with a sentence ("tired, almost whispering"), in 10 languages.'),
                'pros'=>[t('Runs on a T4'), t('Nine ready voices, a voice described in words, or a clone from 3 seconds'), t('Direction in plain words'), t('Apache 2.0: free use, commercial too')],
                'cons'=>[t('A cloned voice takes no direction'), t('Less expressive than Higgs or Fish')],
                'license'=>t('Apache 2.0: free use, commercial too.'),
                'languages'=>$common, 'voices'=>['preset', 'design', 'clone'],
                'presets'=>['Vivian'=>'Vivian', 'Serena'=>'Serena', 'Uncle_Fu'=>'Uncle Fu', 'Dylan'=>'Dylan', 'Eric'=>'Eric', 'Ryan'=>'Ryan', 'Aiden'=>'Aiden', 'Ono_Anna'=>'Ono Anna', 'Sohee'=>'Sohee'],
                'transcript'=>true, 'direction'=>'instruct', 'max_chars'=>3000],
            'fish-drama3'=>['mode'=>'voice', 'label'=>'Fish Audio Drama 3', 'gpu'=>$a100, 'download_gb'=>40,
                'best'=>t('The best open voice in the rankings: drama, dialogue between several voices, cues in brackets.'),
                'pros'=>[t('The highest-rated open voice model'), t('Cues like [whispers] or [laughs] anywhere in the text'), t('Clones a voice with the words it says')],
                'cons'=>[t('Needs an A100 80 GB or a G4: the most expensive GPUs'), t('Portuguese not confirmed'), t('Commercial use only up to US$ 500 thousand a year')],
                'license'=>t('Fish Audio research license: commercial use allowed up to US$ 500 thousand of revenue a year.'),
                'languages'=>['en','zh','ja','ko','es','fr','de','pt'], 'voices'=>['preset', 'clone'], 'presets'=>['default'=>t('The model\'s own voice')], 'transcript'=>true, 'direction'=>'brackets',
                'tags'=>['cue'=>['whispers','laughs','sighs','excited','sad','angry','shouting','crying','surprised','calm']], 'max_chars'=>3000],
            'zonos3-mini'=>['mode'=>'voice', 'label'=>'ZONOS3-Mini', 'gpu'=>$l4, 'download_gb'=>6,
                'best'=>t('Fine control of emotion and delivery, with ready Brazilian Portuguese voices.'),
                'pros'=>[t('Ready voices in Portuguese'), t('Emotion and whisper controlled by dose'), t('Clones a voice without needing its words'), t('Apache 2.0: free use, commercial too')],
                'cons'=>[t('Needs an L4 or larger'), t('New (November 2026): less tested')],
                'license'=>t('Apache 2.0: free use, commercial too.'),
                'languages'=>array_merge($common, ['nl','pl','tr','ar','hi']), 'voices'=>['preset', 'clone'],
                'presets'=>['Portuguese/Leonor_pt_F_1'=>t('Leonor (Portuguese, female)'), 'Portuguese/Thiago_pt_M_1'=>t('Thiago (Portuguese, male)'), 'default'=>t('The model\'s own voice for the language')],
                'transcript'=>false, 'direction'=>'controls',
                'emotions'=>['happy','content','interested','proud','adoring','cute','desirous','ecstatic','confused','realizing','disappointed','embarrassed','guilty','fearful','distressed','pained','angry','disgusted'],
                'max_chars'=>3000],

            // Music --------------------------------------------------------------------------------------------------
            'ace-step-15'=>['mode'=>'music', 'label'=>'ACE-Step 1.5', 'gpu'=>$t4, 'download_gb'=>10,
                'best'=>t('Fast songs with or without vocals, up to 10 minutes, with tempo, key and remix.'),
                'pros'=>[t('Runs on a T4 and makes a song in seconds'), t('Tempo, key and meter honored as asked'), t('Hints per part, like [Chorus - powerful]'), t('Remixes a track of the library'), t('MIT: free use, commercial too')],
                'cons'=>[t('Vocals less convincing than YuE2 or MiniMax'), t('Portuguese not confirmed')],
                'license'=>t('MIT: free use, commercial too.'),
                'languages'=>['en','pt','es','fr','it','de','ja','ko','zh','ru'], 'lyrics'=>true, 'instrumental'=>true, 'seconds'=>[10, 600], 'default_seconds'=>120,
                'ops'=>['new','version','remix'], 'bpm'=>true, 'key'=>true,
                'qualities'=>['turbo'=>t('Turbo: 8 steps, on any GPU'), 'xl'=>t('XL: the larger model, better vocals (L4 or larger)')], 'default_quality'=>'turbo', 'quality_gpu'=>['xl'=>$l4]],
            'yue2'=>['mode'=>'music', 'label'=>'YuE2 (3B)', 'gpu'=>$t4, 'download_gb'=>5,
                'best'=>t('The best vocals of the open models, close to Suno, for whole songs with lyrics.'),
                'pros'=>[t('Vocals and lyrics with the quality of the paid services'), t('Sings the melody of a track of the library in a new style'), t('Runs on a T4 (8-bit)')],
                'cons'=>[t('Always sings: no instrumentals'), t('Slower: several minutes a song'), t('Only English and Chinese are confirmed'), t('Weights for non-commercial use (CC BY-NC), but creators may sell their songs')],
                'license'=>t('CC BY-NC 4.0 weights: the model is for non-commercial use; its authors allow creators to sell the songs they make.'),
                'languages'=>['en','zh','ja','ko','pt','es'], 'lyrics'=>true, 'instrumental'=>false, 'seconds'=>[30, 360], 'default_seconds'=>180,
                'ops'=>['new','version','restyle'], 'bpm'=>false, 'key'=>false,
                'qualities'=>['full'=>t('Plans melody and chords first (best)'), 'melody'=>t('Plans only the melody'), 'off'=>t('No planning (fastest)')], 'default_quality'=>'full'],
            'minimax-music3'=>['mode'=>'music', 'label'=>'MiniMax Music 3', 'gpu'=>$l4, 'download_gb'=>14,
                'best'=>t('Polished songs with detailed control of the vocals and the arrangement of each part.'),
                'pros'=>[t('Very polished production and vocals'), t('Vocals and arrangement described apart'), t('Commercial use allowed')],
                'cons'=>[t('Needs an L4 or larger'), t('Up to 6 minutes'), t('Commercial use must say "MiniMax-Music3", up to US$ 20 million a year')],
                'license'=>t('MiniMax Music 3 license: commercial use allowed up to US$ 20 million a year, saying the song was made with MiniMax-Music3.'),
                'languages'=>['en','zh','pt','es','ja','ko'], 'lyrics'=>true, 'instrumental'=>true, 'seconds'=>[10, 360], 'default_seconds'=>150,
                'ops'=>['new','version'], 'bpm'=>true, 'key'=>true,
                'qualities'=>['int8'=>t('8-bit: fits an L4'), 'fp16'=>t('Full precision (A100 or larger)')], 'default_quality'=>'int8', 'quality_gpu'=>['fp16'=>$gpu('A100', 38000, 80)]],
            'stable-audio-3'=>['mode'=>'music', 'label'=>'Stable Audio 3 Medium', 'gpu'=>$t4, 'download_gb'=>10,
                'best'=>t('Instrumentals, background music, single instruments and sound effects.'),
                'pros'=>[t('Runs on a T4 in seconds'), t('Sound effects and isolated instruments, not only music')],
                'cons'=>[t('Does not sing: no lyrics'), t('Commercial use only up to US$ 1 million a year')],
                'license'=>t('Stability AI Community License: free use, commercial too up to US$ 1 million of revenue a year.'),
                'languages'=>[], 'lyrics'=>false, 'instrumental'=>true, 'seconds'=>[1, 380], 'default_seconds'=>60,
                'ops'=>['new','version'], 'bpm'=>true, 'key'=>true,
                'qualities'=>['music'=>t('Music'), 'instrument'=>t('A single instrument'), 'sfx'=>t('Sound effect')], 'default_quality'=>'music'],
        ];
    }

    public static function engine(string $id): ?array { return self::engines()[$id] ?? null; }

    /** The first model of a kind, the one a new request starts with. */
    public static function defaultEngine(string $mode): string
    {
        foreach (self::engines() as $id => $e) if ($e['mode'] === $mode) return $id;
        throw new \LogicException('No model for '.$mode);
    }

    /** What the page and the MCP show of the models: the GPU each needs by name and memory (MB), to tell a GPU too small. */
    public static function shown(): array
    {
        $out = [];
        foreach (self::engines() as $id => $e) {
            $e['gpu_mb'] = $e['gpu']['min_mb']; $e['gpu'] = $e['gpu']['name'];
            if (isset($e['quality_gpu'])) $e['quality_gpu'] = array_map(fn($g) => $g['name'], $e['quality_gpu']);
            $out[$id] = $e;
        }
        return ['engines'=>$out, 'languages'=>self::languages(), 'formats'=>self::FORMATS, 'tags'=>Music::TAGS, 'keys'=>Music::keys(), 'meters'=>Music::METERS];
    }

    /**
     * The GPU a request needs: its model's, or a larger one for a quality that asks for it (ACE-Step XL, MiniMax at
     * full precision). The worker only takes requests that fit its GPU.
     * @return array{name:string,min_mb:int,min_sm:int}
     */
    public static function needs(string $engine, ?string $quality = null): array
    {
        $e = self::engine($engine) ?? throw new HttpError(422, t('Choose a voice or music model.'));
        return $quality !== null && isset($e['quality_gpu'][$quality]) ? $e['quality_gpu'][$quality] : $e['gpu'];
    }

    private static function line(mixed $v, int $max): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($v) ? $v : '') ?? ''), 0, $max);
    }

    /** Text as written (line breaks kept, control characters out), cut at $max characters. */
    public static function text(mixed $v, int $max): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", is_string($v) ? $v : '');
        $s = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', '', $s) ?? '';
        return mb_substr(trim(preg_replace("/\n{3,}/", "\n\n", $s) ?? ''), 0, $max);
    }

    /**
     * The options of a request, valid and complete. $input: mode, engine and the fields of its kind; $media: what it
     * brings from the library (role voice: the reference of a cloned voice; role source: the track a remix or a new
     * style starts from), already checked by Jobs. A voice: text, language, voice (preset, design, clone), preset,
     * design, direction, emotion, delivery, speed. A song: song (Music::song), seconds, quality, op, strength. Both: seed,
     * format, title.
     * @param list<array{role:string}> $media
     */
    public static function options(array $input, array $media = []): array
    {
        $mode = (string)($input['mode'] ?? 'voice');
        if (!in_array($mode, self::MODES, true)) throw new HttpError(422, t('Choose voice or music.'));
        $engine = (string)($input['engine'] ?? self::defaultEngine($mode));
        $e = self::engine($engine);
        if ($e === null || $e['mode'] !== $mode) throw new HttpError(422, $mode === 'voice' ? t('Choose a voice model.') : t('Choose a music model.'));
        $seed = $input['seed'] ?? null;
        if ($seed !== null && (!is_int($seed) || $seed < 0 || $seed > 2 ** 53)) throw new HttpError(422, t('Invalid seed.'));
        $format = (string)($input['format'] ?? 'mp3');
        if (!in_array($format, self::FORMATS, true)) throw new HttpError(422, t('Choose MP3, FLAC or WAV.'));
        $language = (string)($input['language'] ?? 'auto');
        if (!isset(self::languages()[$language])) throw new HttpError(422, t('Choose a language from the list.'));
        $roles = array_count_values(array_map(fn($m) => (string)$m['role'], $media));
        $o = ['mode'=>$mode, 'engine'=>$engine, 'seed'=>$seed, 'format'=>$format, 'language'=>$language];
        return $mode === 'voice' ? $o + self::voiceOptions($input, $e, $roles) : $o + self::musicOptions($input, $e, $roles);
    }

    private static function voiceOptions(array $input, array $e, array $roles): array
    {
        $text = self::text($input['text'] ?? '', $e['max_chars'] + 1);
        if ($text === '' || mb_strlen($text) > $e['max_chars']) throw new HttpError(422, t('Write the text to say, in up to {n} characters.', ['n'=>I18n::number($e['max_chars'])]));
        $voice = (string)($input['voice'] ?? $e['voices'][0]);
        if (!in_array($voice, $e['voices'], true)) throw new HttpError(422, t('{model} has no voice of this kind.', ['model'=>$e['label']]));
        if (($roles['source'] ?? 0) > 0) throw new HttpError(422, t('A voice is not made from another track: clone it instead.'));
        $o = ['text'=>$text, 'voice'=>$voice];
        if ($voice === 'preset') {
            $preset = (string)($input['preset'] ?? array_key_first($e['presets']));
            if (!isset($e['presets'][$preset])) throw new HttpError(422, t('Choose one of the model\'s voices.'));
            $o['preset'] = $preset;
        } elseif ($voice === 'design') {
            $design = self::line($input['design'] ?? '', 600);
            if ($design === '') throw new HttpError(422, t('Describe the voice: who speaks, age, timbre, accent.'));
            $o['design'] = $design;
        }
        if ($voice === 'clone') {
            if (($roles['voice'] ?? 0) !== 1) throw new HttpError(422, t('Choose the track of the voice to clone.'));
            // Only a voice of one's own, or one its owner allowed: Colab's rules and the models' licenses forbid the rest.
            if (($input['consent'] ?? false) !== true) throw new HttpError(422, t('Confirm that the voice is yours or that you have permission to use it.'));
        } elseif (($roles['voice'] ?? 0) > 0) throw new HttpError(422, t('A reference voice is only used to clone a voice.'));
        $o['direction'] = self::line($input['direction'] ?? '', 400);
        $emotion = (string)($input['emotion'] ?? '');
        $known = $e['direction'] === 'controls' ? ($e['emotions'] ?? []) : ($e['tags']['emotion'] ?? []);
        if ($emotion !== '' && !in_array($emotion, $known, true)) throw new HttpError(422, t('{model} does not know this emotion.', ['model'=>$e['label']]));
        $o['emotion'] = $emotion;
        $strength = filter_var($input['emotion_strength'] ?? 1.5, FILTER_VALIDATE_FLOAT);
        if ($strength === false || $strength < 0.5 || $strength > 2.5) throw new HttpError(422, t('Choose an intensity from 0.5 to 2.5.'));
        $o['emotion_strength'] = round((float)$strength, 2);
        $delivery = (string)($input['delivery'] ?? '');
        if ($delivery !== '' && !in_array($delivery, ['whisper', 'loud', 'sing'], true)) throw new HttpError(422, t('Invalid way of speaking.'));
        $o['delivery'] = $delivery;
        $speed = (string)($input['speed'] ?? 'normal');
        if (!in_array($speed, self::SPEEDS, true)) throw new HttpError(422, t('Invalid speed.'));
        $o['speed'] = $speed;
        $o['title'] = self::line($input['title'] ?? '', 160);
        return $o;
    }

    private static function musicOptions(array $input, array $e, array $roles): array
    {
        $op = (string)($input['op'] ?? 'new');
        if (!in_array($op, $e['ops'], true)) throw new HttpError(422, t('{model} cannot do this with a track.', ['model'=>$e['label']]));
        if (($roles['voice'] ?? 0) > 0) throw new HttpError(422, t('A reference voice is only used to clone a voice.'));
        if (in_array($op, ['remix', 'restyle'], true) !== (($roles['source'] ?? 0) === 1)) throw new HttpError(422, t('Choose the track to start from.'));
        $song = Music::song(is_array($input['song'] ?? null) ? $input['song'] : [], $e);
        $seconds = filter_var($input['seconds'] ?? $e['default_seconds'], FILTER_VALIDATE_FLOAT);
        if ($seconds === false || $seconds < $e['seconds'][0] || $seconds > $e['seconds'][1])
            throw new HttpError(422, t('{model} makes tracks from {min} to {max} seconds.', ['model'=>$e['label'], 'min'=>$e['seconds'][0], 'max'=>$e['seconds'][1]]));
        $quality = (string)($input['quality'] ?? $e['default_quality']);
        if (!isset($e['qualities'][$quality])) throw new HttpError(422, t('Invalid quality.'));
        $o = ['song'=>$song, 'seconds'=>round((float)$seconds, 2), 'quality'=>$quality, 'op'=>$op];
        if ($op === 'remix') {
            // How far the remix goes from the track: little keeps its sound, much keeps only its outline.
            $strength = filter_var($input['strength'] ?? 0.6, FILTER_VALIDATE_FLOAT);
            if ($strength === false || $strength < 0.1 || $strength > 0.95) throw new HttpError(422, t('Choose how much to change, from 0.1 to 0.95.'));
            $o['strength'] = round((float)$strength, 2);
        }
        $o['title'] = self::line($input['title'] ?? ($song['title'] ?? ''), 160);
        return $o;
    }

    /** A short title for a track made from these options, when none was given. */
    public static function title(array $o): string
    {
        if (($o['title'] ?? '') !== '') return $o['title'];
        if ($o['mode'] === 'voice') return mb_substr(preg_replace('/<\|[^|]*\|>|\[[^\]]{1,40}\]/u', '', preg_replace('/\s+/u', ' ', $o['text']) ?? '') ?? '', 0, 80) ?: t('Voice');
        $song = $o['song'];
        $first = '';
        foreach (Music::sections($song['lyrics']) as $s) if ($s['lines']) { $first = $s['lines'][0]; break; }
        return mb_substr($first !== '' ? $first : ($song['style'] !== '' ? $song['style'] : t('Music')), 0, 80);
    }

    /**
     * What the worker gets to make a request: the options, with a song put in the form of its model (Music::prepare)
     * and a voice's text with its direction where the model reads it (prepareVoice).
     */
    public static function prepare(array $o): array
    {
        return $o['mode'] === 'music' ? $o + ['prepared'=>Music::prepare($o['engine'], $o['song'], (float)$o['seconds'], (string)$o['language'], (string)$o['quality'])]
            : $o + ['prepared'=>self::prepareVoice($o)];
    }

    /**
     * A voice request in the form of its model: Higgs reads tags at the start of the text (<|emotion:…|>,
     * <|style:whispering|>, <|prosody:speed_slow|>); VoxCPM2 a description in parentheses before it; Qwen3-TTS an
     * instruction apart; Fish cues in brackets; ZONOS3 doses of emotion and delivery.
     */
    public static function prepareVoice(array $o): array
    {
        $e = self::engine($o['engine']);
        $text = $o['text']; $direction = $o['direction'] ?? ''; $emotion = $o['emotion'] ?? ''; $delivery = $o['delivery'] ?? ''; $speed = $o['speed'] ?? 'normal';
        $out = ['text'=>$text];
        switch ($e['direction']) {
            case 'tags':
                $lead = '';
                if ($emotion !== '') $lead .= "<|emotion:$emotion|>";
                if ($delivery !== '') $lead .= '<|style:'.['whisper'=>'whispering', 'loud'=>'shouting', 'sing'=>'singing'][$delivery].'|>';
                if ($speed !== 'normal') $lead .= '<|prosody:speed_'.$speed.'|>';
                // Higgs takes no instruction in words: its tags are its direction.
                $out['text'] = $lead.$text;
                break;
            case 'parens':
                $parts = array_filter([$o['voice'] === 'design' ? ($o['design'] ?? '') : '', $direction, $emotion,
                    ['whisper'=>'whispering', 'loud'=>'loud and projected', 'sing'=>'singing', ''=>''][$delivery], $speed === 'normal' ? '' : ($speed === 'slow' ? 'slow pace' : 'fast pace')]);
                $out['text'] = $parts ? '('.implode(', ', $parts).')'.$text : $text;
                break;
            case 'instruct':
                $parts = array_filter([$o['voice'] === 'design' ? ($o['design'] ?? '') : '', $direction, $emotion,
                    ['whisper'=>'Whisper.', 'loud'=>'Speak loudly.', 'sing'=>'Sing it.', ''=>''][$delivery], $speed === 'normal' ? '' : ($speed === 'slow' ? 'Speak slowly.' : 'Speak fast.')]);
                // A cloned voice takes no instruction (the model's Base variant).
                $out['instruct'] = $o['voice'] === 'clone' ? '' : implode(' ', $parts);
                break;
            case 'brackets':
                $cues = array_filter([$emotion, ['whisper'=>'whispers', 'loud'=>'shouting', 'sing'=>'singing', ''=>''][$delivery], $direction !== '' ? $direction : '']);
                $out['text'] = ($cues ? '['.implode(', ', $cues).'] ' : '').$text;
                break;
            case 'controls':
                $controls = [];
                if ($emotion !== '') $controls['emotions.'.$emotion] = (float)$o['emotion_strength'];
                if ($delivery === 'whisper') $controls['delivery.whisper'] = 1.5;
                if ($delivery === 'loud') $controls['delivery.loud'] = 1.5;
                if ($speed !== 'normal') $controls['delivery.tempo'] = $speed === 'slow' ? -1.0 : 1.0;
                $out['controls'] = $controls;
                break;
        }
        // The language as each model names it.
        $language = $o['language'] ?? 'auto';
        $out['language_name'] = $language === 'auto' ? 'Auto' : ['pt'=>'Portuguese', 'en'=>'English', 'es'=>'Spanish', 'fr'=>'French', 'it'=>'Italian', 'de'=>'German',
            'ja'=>'Japanese', 'ko'=>'Korean', 'zh'=>'Chinese', 'ru'=>'Russian'][$language];
        $out['language_code'] = ['auto'=>'en_us', 'pt'=>'pt_br', 'en'=>'en_us', 'es'=>'es', 'fr'=>'fr_fr', 'it'=>'it', 'de'=>'de', 'ja'=>'ja', 'ko'=>'ko', 'zh'=>'cmn', 'ru'=>'ru'][$language];
        // What the details show of it: the text as the model reads it, and its instruction or doses apart.
        $shown = $out['text'];
        if (($out['instruct'] ?? '') !== '') $shown .= "\n\ninstruct: ".$out['instruct'];
        if (!empty($out['controls'])) $shown .= "\n\n".implode("\n", array_map(fn($k, $v) => "$k: $v", array_keys($out['controls']), $out['controls']));
        $out['shown'] = $shown;
        return $out;
    }

    /**
     * Format of a sound from its first bytes: MP3 (an ID3 tag or a frame), WAV, FLAC, Ogg (Vorbis, Opus) or M4A (an MP4
     * whose brand says audio). Null for anything else.
     */
    public static function type(string $head): ?string
    {
        if (str_starts_with($head, 'ID3') || (strlen($head) >= 2 && $head[0] === "\xFF" && (ord($head[1]) & 0xE0) === 0xE0 && (ord($head[1]) & 0x06) !== 0)) return 'audio/mpeg';
        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE') return 'audio/wav';
        if (str_starts_with($head, 'fLaC')) return 'audio/flac';
        if (str_starts_with($head, 'OggS')) return 'audio/ogg';
        if (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), ['M4A ', 'M4B ', 'mp42', 'isom', 'dash'], true)) return 'audio/mp4';
        if (str_starts_with($head, "\x1A\x45\xDF\xA3")) return 'audio/webm';
        return null;
    }

    /**
     * What a sound file says of itself, read from its headers without decoding it (a sound brought over MCP, where no
     * browser measured it): its length in seconds, sample rate and channels, each null when the file doesn't say.
     * WAV (fmt and data), FLAC (STREAMINFO), MP3 (Xing, Info or VBRI, else its bit rate), Ogg (Vorbis or Opus: the
     * last page's position) and M4A (mvhd). @return array{duration:?float,sample_rate:?int,channels:?int}
     */
    public static function probe(string $bytes): array
    {
        $out = ['duration'=>null, 'sample_rate'=>null, 'channels'=>null];
        $type = self::type(substr($bytes, 0, 16)); $size = strlen($bytes);
        $u16 = static fn(int $at, bool $big = false) => $at + 2 <= $size ? unpack($big ? 'n' : 'v', substr($bytes, $at, 2))[1] : 0;
        $u32 = static fn(int $at, bool $big = false) => $at + 4 <= $size ? unpack($big ? 'N' : 'V', substr($bytes, $at, 4))[1] : 0;
        if ($type === 'audio/wav') {
            $rate = 0; $byteRate = 0;
            for ($at = 12; $at + 8 <= $size;) {
                $id = substr($bytes, $at, 4); $length = $u32($at + 4);
                if ($id === 'fmt ') { $out['channels'] = $u16($at + 10) ?: null; $rate = $u32($at + 12); $byteRate = $u32($at + 16); }
                if ($id === 'data') { $data = min($length, $size - $at - 8); if ($byteRate > 0) $out['duration'] = $data / $byteRate; break; }
                $at += 8 + $length + ($length & 1);
            }
            $out['sample_rate'] = $rate ?: null;
        } elseif ($type === 'audio/flac' && $size >= 26) {
            $b = substr($bytes, 18, 8);
            $rate = (ord($b[0]) << 12) | (ord($b[1]) << 4) | (ord($b[2]) >> 4);
            $channels = ((ord($b[2]) >> 1) & 7) + 1;
            $samples = ((ord($b[3]) & 0x0F) << 32) | (ord($b[4]) << 24) | (ord($b[5]) << 16) | (ord($b[6]) << 8) | ord($b[7]);
            if ($rate > 0) { $out['sample_rate'] = $rate; $out['channels'] = $channels; if ($samples > 0) $out['duration'] = $samples / $rate; }
        } elseif ($type === 'audio/mpeg') {
            $at = 0;
            if (str_starts_with($bytes, 'ID3') && $size >= 10) $at = 10 + ((ord($bytes[6]) & 0x7F) << 21 | (ord($bytes[7]) & 0x7F) << 14 | (ord($bytes[8]) & 0x7F) << 7 | (ord($bytes[9]) & 0x7F));
            for ($end = min($size - 4, $at + 65536); $at < $end; $at++) {
                if ($bytes[$at] !== "\xFF" || (ord($bytes[$at + 1]) & 0xE0) !== 0xE0) continue;
                $h = $u32($at, true);
                $version = ($h >> 19) & 3; $layer = ($h >> 17) & 3; $bitIndex = ($h >> 12) & 15; $rateIndex = ($h >> 10) & 3; $mode = ($h >> 6) & 3;
                if ($version === 1 || $layer !== 1 || $bitIndex === 0 || $bitIndex === 15 || $rateIndex === 3) continue;
                $mpeg1 = $version === 3;
                $rate = [[11025, 12000, 8000], [0, 0, 0], [22050, 24000, 16000], [44100, 48000, 32000]][$version][$rateIndex];
                $kbps = ($mpeg1 ? [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320] : [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160])[$bitIndex];
                $perFrame = $mpeg1 ? 1152 : 576;
                $out['sample_rate'] = $rate; $out['channels'] = $mode === 3 ? 1 : 2;
                $side = $mpeg1 ? ($mode === 3 ? 17 : 32) : ($mode === 3 ? 9 : 17);
                $tag = substr($bytes, $at + 4 + $side, 4); $frames = 0;
                if (($tag === 'Xing' || $tag === 'Info') && ($u32($at + 8 + $side, true) & 1)) $frames = $u32($at + 12 + $side, true);
                elseif (substr($bytes, $at + 36, 4) === 'VBRI') $frames = $u32($at + 36 + 14, true);
                $out['duration'] = $frames > 0 ? $frames * $perFrame / $rate : ($size - $at) * 8 / ($kbps * 1000);
                break;
            }
        } elseif ($type === 'audio/ogg') {
            $head = substr($bytes, 0, 512); $preskip = 0; $rate = 0;
            if (($v = strpos($head, "\x01vorbis")) !== false) { $out['channels'] = ord($head[$v + 11] ?? "\0") ?: null; $rate = $u32($v + 12); }
            elseif (($o = strpos($head, 'OpusHead')) !== false) { $out['channels'] = ord($head[$o + 9] ?? "\0") ?: null; $preskip = $u16($o + 10); $rate = 48000; $out['sample_rate'] = $u32($o + 12) ?: 48000; }
            $last = strrpos($bytes, 'OggS');
            if ($rate > 0 && $last !== false && $last + 14 <= $size) {
                $granule = unpack('P', substr($bytes, $last + 6, 8))[1];
                if ($granule > 0) $out['duration'] = max(0, $granule - $preskip) / $rate;
            }
            $out['sample_rate'] ??= $rate ?: null;
        } elseif ($type === 'audio/mp4') {
            if (($m = strpos($bytes, 'mvhd')) !== false) {
                $v1 = ord($bytes[$m + 4] ?? "\0") === 1;
                $scale = $u32($m + ($v1 ? 24 : 16), true);
                $length = $v1 ? unpack('J', substr($bytes, $m + 28, 8))[1] : $u32($m + 20, true);
                if ($scale > 0) $out['duration'] = $length / $scale;
            }
            if (($a = strpos($bytes, 'mp4a')) !== false) { $out['channels'] = $u16($a + 20, true) ?: null; $out['sample_rate'] = $u16($a + 28, true) ?: null; }
        }
        if ($out['duration'] !== null && ($out['duration'] <= 0 || !is_finite($out['duration']))) $out['duration'] = null;
        if ($out['duration'] !== null) $out['duration'] = round($out['duration'], 3);
        return $out;
    }

    /** The file extension of a sound's format. */
    public static function extension(string $mime): string
    {
        return ['audio/mpeg'=>'mp3', 'audio/wav'=>'wav', 'audio/flac'=>'flac', 'audio/ogg'=>'ogg', 'audio/mp4'=>'m4a', 'audio/webm'=>'webm'][$mime] ?? 'bin';
    }

    /**
     * The prompt of a cover or poster for a track, made by the image generator: its title, style and the mood of its
     * lyrics, as an album cover (square) or a poster (tall), with no text unless asked (the generators misspell it).
     */
    public static function coverPrompt(array $track, string $shape = 'cover', string $extra = ''): string
    {
        $o = is_array($track['options'] ?? null) ? $track['options'] : [];
        $title = trim((string)($track['title'] ?? ''));
        $song = is_array($o['song'] ?? null) ? $o['song'] : [];
        $style = trim((string)($song['style'] ?? ''));
        $lyrics = '';
        foreach (Music::sections((string)($song['lyrics'] ?? '')) as $s) foreach ($s['lines'] as $line) { if (mb_strlen($lyrics) > 400) break 2; $lyrics .= $line.' / '; }
        $what = $shape === 'poster' ? 'a tall poster for a song' : 'a square album cover for a song';
        $parts = ["Design $what".($title !== '' ? " titled \"$title\"" : '').'.'];
        if ($style !== '') $parts[] = "Its music: $style.";
        elseif (($o['mode'] ?? '') === 'voice') $parts[] = 'It is a spoken recording: '.mb_substr((string)($o['text'] ?? ''), 0, 300).'.';
        if ($lyrics !== '') $parts[] = 'The mood and images of its lyrics: '.rtrim($lyrics, ' /').'.';
        $parts[] = $extra !== '' ? $extra : 'A striking, original image that captures the feeling of the song, with no text or lettering.';
        return implode(' ', $parts);
    }

    /** The prompt of a cover or poster for a music album: its name and the styles of its tracks (rows of Vault::tracks). */
    public static function albumPrompt(string $name, array $tracks, string $shape = 'cover', string $extra = ''): string
    {
        $styles = [];
        foreach ($tracks as $t) { $style = trim((string)($t['style'] ?? '')); if ($style !== '' && count($styles) < 6) $styles[$style] = true; }
        $titles = array_slice(array_values(array_filter(array_map(fn($t) => trim((string)($t['title'] ?? '')), $tracks))), 0, 8);
        $what = $shape === 'poster' ? 'a tall poster for a music album' : 'a square cover for a music album';
        $parts = ["Design $what titled \"$name\"."];
        if ($styles) $parts[] = 'Its music: '.implode('; ', array_keys($styles)).'.';
        if ($titles) $parts[] = 'Its songs: '.implode(', ', $titles).'.';
        $parts[] = $extra !== '' ? $extra : 'One striking, original image that ties the album together, with no text or lettering.';
        return implode(' ', $parts);
    }
}
