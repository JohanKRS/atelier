<?php
declare(strict_types=1);
namespace Studio;

/**
 * A song as the person writes it, once, in one neutral form, and as each music model reads it best. The neutral form:
 * the style (genre, mood, instruments, production: a short list, genre first), the vocals, the arrangement, the tempo,
 * the key, the meter, the language and the lyrics with their parts as tags on lines of their own, each with an
 * optional hint after a dash ("[Chorus - powerful]"). Parts named in Portuguese are understood too ("[Refrão]").
 *
 * The models differ (see the research of 29/11/2026 on lyrics and prompts):
 * - ACE-Step 1.5: the style as its caption, the hints inside the tags, tempo, key, meter and duration as parameters.
 * - YuE2: clean lyrics (its own seven tags, no hints: whatever is in the lyrics tends to be sung) with a blank line
 *   between parts; vocals, instruments, mood and tempo all in the style, a list with commas.
 * - MiniMax Music 3: a caption in three blocks (Global Metadata, Vocal Details, Arrangement, where the hints of the
 *   parts go) and every tag alone on its line (a tag and a lyric on one line loses the lyric); "(instrumental)" for
 *   no vocals.
 * - Stable Audio 3: no lyrics; one prompt that starts with its TrackType (Music, with VocalType: Instrumental; Instrument; SFX), tempo in the text.
 */
final class Music
{
    /** The parts of a song the page offers as buttons, in the order they usually come. */
    public const TAGS = ['Intro', 'Verse', 'Pre-Chorus', 'Chorus', 'Post-Chorus', 'Bridge', 'Instrumental', 'Solo', 'Outro'];
    /** Meters, as beats in a bar (ACE-Step's names): 2/4, 3/4, 4/4, 6/8. */
    public const METERS = ['2'=>'2/4', '3'=>'3/4', '4'=>'4/4', '6'=>'6/8'];
    public const MAX_LYRICS = 6000;

    /** Keys as the models name them: "C major", "F# minor". */
    public static function keys(): array
    {
        $out = [];
        foreach (['major', 'minor'] as $q) foreach (['C','C#','Db','D','D#','Eb','E','F','F#','Gb','G','G#','Ab','A','A#','Bb','B'] as $root) $out[] = "$root $q";
        return $out;
    }

    /** A key as written by a person or a model ("D Major", "Am", "f# minor") in the models' form, or null. */
    public static function key(mixed $v): ?string
    {
        $s = trim(is_string($v) ? $v : '');
        if ($s === '') return null;
        if (!preg_match('/\A([A-Ga-g])\s*([#b♯♭]?)\s*([A-Za-z]*)\z/u', str_replace(['-', '_'], ' ', $s), $m)) return null;
        $root = strtoupper($m[1]).strtr($m[2], ['♯'=>'#', '♭'=>'b']);
        // "m" is minor and "M" major; the words in any case.
        $q = $m[3];
        $quality = match (true) { $q === '' || $q === 'M' || in_array(strtolower($q), ['maj', 'major'], true) => 'major', $q === 'm' || in_array(strtolower($q), ['min', 'minor'], true) => 'minor', default => null };
        if ($quality === null) return null;
        $key = "$root $quality";
        return in_array($key, self::keys(), true) ? $key : null;
    }

    /** A meter as written ("4/4", "6/8", "3") as beats in a bar, or null. */
    public static function meter(mixed $v): ?string
    {
        $s = trim(is_string($v) || is_int($v) ? (string)$v : '');
        if ($s === '') return null;
        if (isset(self::METERS[$s])) return $s;
        $found = array_search($s, self::METERS, true);
        return $found === false ? null : (string)$found;
    }

    /**
     * The song of a request, valid: title, style, vocal, arrangement, lyrics, instrumental, bpm, key, meter. A model that
     * doesn't sing (Stable Audio) keeps no lyrics; one that always sings (YuE2) needs them.
     */
    public static function song(array $in, array $engine): array
    {
        $line = static fn(mixed $v, int $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($v) ? $v : '') ?? ''), 0, $max);
        $style = $line($in['style'] ?? '', 800);
        if ($style === '') throw new HttpError(422, t('Describe the style: genre, mood, instruments.'));
        $lyrics = Audio::text($in['lyrics'] ?? '', self::MAX_LYRICS + 1);
        if (mb_strlen($lyrics) > self::MAX_LYRICS) throw new HttpError(422, t('Write lyrics of up to {n} characters.', ['n'=>I18n::number(self::MAX_LYRICS)]));
        $instrumental = ($in['instrumental'] ?? false) === true;
        if (!$engine['lyrics']) { $lyrics = ''; $instrumental = true; }
        if (!$instrumental && !array_filter(self::sections($lyrics), fn($s) => $s['lines'])) {
            if (!$engine['instrumental']) throw new HttpError(422, t('{model} always sings: write the lyrics, or choose another model for an instrumental.', ['model'=>$engine['label']]));
            $instrumental = true;
        }
        if ($instrumental && !$engine['instrumental']) throw new HttpError(422, t('{model} always sings: write the lyrics, or choose another model for an instrumental.', ['model'=>$engine['label']]));
        if ($instrumental) $lyrics = $engine['lyrics'] ? $lyrics : '';
        $bpm = $in['bpm'] ?? null;
        if ($bpm === '' || $bpm === 0) $bpm = null;
        if ($bpm !== null) {
            $bpm = filter_var($bpm, FILTER_VALIDATE_INT);
            if ($bpm === false || $bpm < 30 || $bpm > 300) throw new HttpError(422, t('Choose a tempo from 30 to 300 BPM.'));
        }
        $key = null;
        if (($in['key'] ?? '') !== '' && $in['key'] !== null) { $key = self::key($in['key']); if ($key === null) throw new HttpError(422, t('Choose a key from the list.')); }
        $meter = null;
        if (($in['meter'] ?? '') !== '' && $in['meter'] !== null) { $meter = self::meter($in['meter']); if ($meter === null) throw new HttpError(422, t('Choose a meter from the list.')); }
        return ['title'=>$line($in['title'] ?? '', 160), 'style'=>$style, 'vocal'=>$instrumental ? '' : $line($in['vocal'] ?? '', 400), 'arrangement'=>$line($in['arrangement'] ?? '', 1000),
            'lyrics'=>$lyrics, 'instrumental'=>$instrumental, 'bpm'=>$bpm, 'key'=>$key, 'meter'=>$meter];
    }

    /**
     * The parts of lyrics: each tag line ("[Chorus]", "[Chorus - powerful]", "[Refrão: forte]") starts a part with its
     * name and hint; lines before the first tag form a part with no name. A lyric written on the tag's own line belongs to
     * that part. Empty lines are dropped.
     * @return list<array{tag:?string,hint:string,lines:list<string>}>
     */
    public static function sections(string $lyrics): array
    {
        $out = []; $current = null;
        foreach (preg_split('/\R/u', $lyrics) ?: [] as $raw) {
            $line = trim($raw);
            if ($line === '') continue;
            if (preg_match('/\A\[([^\]\n]{1,60})\]\s*(.*)\z/u', $line, $m)) {
                if ($current !== null) $out[] = $current;
                $parts = preg_split('/\s+[-–—:]\s+|\s*:\s*|\s+-\s*|\s*[–—]\s*/u', trim($m[1]), 2) ?: [trim($m[1])];
                $current = ['tag'=>trim($parts[0]), 'hint'=>trim($parts[1] ?? ''), 'lines'=>[]];
                if (trim($m[2]) !== '') $current['lines'][] = trim($m[2]);
                continue;
            }
            $current ??= ['tag'=>null, 'hint'=>'', 'lines'=>[]];
            $current['lines'][] = $line;
        }
        if ($current !== null) $out[] = $current;
        return $out;
    }

    /**
     * What kind of part a tag is, in English (with its number when it has one): "Verso 2" is ["Verse", 2]; "Refrão final"
     * is ["Final Chorus", null]. Unknown names stay as written.
     * @return array{0:string,1:?int}
     */
    public static function canon(?string $tag): array
    {
        if ($tag === null || trim($tag) === '') return ['Verse', null];
        $s = mb_strtolower(trim($tag));
        $n = preg_match('/(\d+)\s*\z/', $s, $m) ? (int)$m[1] : null;
        $s = trim(preg_replace('/\s*\d+\s*\z/', '', $s) ?? $s);
        $s = strtr($s, ['ã'=>'a', 'á'=>'a', 'â'=>'a', 'é'=>'e', 'ê'=>'e', 'í'=>'i', 'ó'=>'o', 'ô'=>'o', 'ú'=>'u', 'ç'=>'c']);
        $map = ['intro'=>'Intro', 'introducao'=>'Intro', 'abertura'=>'Intro', 'verse'=>'Verse', 'verso'=>'Verse', 'estrofe'=>'Verse', 'pre-chorus'=>'Pre-Chorus', 'pre chorus'=>'Pre-Chorus',
            'prechorus'=>'Pre-Chorus', 'pre-refrao'=>'Pre-Chorus', 'pre refrao'=>'Pre-Chorus', 'chorus'=>'Chorus', 'refrao'=>'Chorus', 'coro'=>'Chorus', 'hook'=>'Chorus', 'gancho'=>'Chorus',
            'final chorus'=>'Final Chorus', 'refrao final'=>'Final Chorus', 'last chorus'=>'Final Chorus', 'post-chorus'=>'Post-Chorus', 'post chorus'=>'Post-Chorus', 'pos-refrao'=>'Post-Chorus',
            'bridge'=>'Bridge', 'ponte'=>'Bridge', 'instrumental'=>'Instrumental', 'interlude'=>'Interlude', 'interludio'=>'Interlude', 'break'=>'Interlude', 'breakdown'=>'Breakdown',
            'build'=>'Build', 'drop'=>'Drop', 'solo'=>'Solo', 'guitar solo'=>'Guitar Solo', 'solo de guitarra'=>'Guitar Solo', 'piano solo'=>'Solo', 'solo de piano'=>'Solo',
            'outro'=>'Outro', 'final'=>'Outro', 'encerramento'=>'Outro', 'fim'=>'Outro', 'fade out'=>'Fade Out', 'main theme'=>'Main Theme', 'tema'=>'Main Theme'];
        return [$map[$s] ?? trim($tag), $n];
    }

    /** A part's name in the seven tags YuE2 knows. */
    private static function yueTag(string $kind): string
    {
        return match ($kind) {
            'Intro' => 'Intro', 'Pre-Chorus' => 'Pre-Chorus', 'Chorus', 'Final Chorus', 'Post-Chorus' => 'Chorus', 'Bridge' => 'Bridge',
            'Outro', 'Fade Out' => 'Outro', 'Instrumental', 'Interlude', 'Breakdown', 'Build', 'Drop', 'Solo', 'Guitar Solo', 'Main Theme' => 'Interlude', default => 'Verse',
        };
    }

    /** A part's name in the tags MiniMax Music 3 knows. */
    private static function minimaxTag(string $kind): string
    {
        return match ($kind) {
            'Intro' => 'Intro', 'Pre-Chorus' => 'Pre-Chorus', 'Chorus', 'Final Chorus' => 'Chorus', 'Post-Chorus' => 'Post-Chorus', 'Bridge' => 'Bridge',
            'Outro', 'Fade Out' => 'Outro', 'Solo', 'Guitar Solo' => 'Solo', 'Instrumental', 'Interlude', 'Breakdown', 'Build', 'Drop', 'Main Theme' => 'Instrumental', default => 'Verse',
        };
    }

    /**
     * A tempo for a song that gave none (ACE-Step needs one): from words of its style, else a medium 110. The person sees
     * it in the details and can set it.
     */
    public static function guessBpm(string $style): int
    {
        $s = mb_strtolower($style);
        foreach ([['/drum ?(and|&|n) ?bass|dnb|jungle/', 172], ['/punk|thrash|speed metal|hardcore/', 168], ['/metal/', 140], ['/techno|trance|hardstyle/', 132],
            ['/house|edm|dance|disco|funk|electro/', 124], ['/samba|axé|axe|frevo|forró|forro/', 110], ['/reggaeton|dancehall|afrobeat/', 96], ['/hip ?hop|rap|trap|lo-?fi|boom ?bap/', 88],
            ['/bossa|mpb|soul|r&b|rnb|neo-soul/', 92], ['/ballad|balada|slow|lento|ambient|lullaby|ninar|acoustic|folk|piano/', 76]] as [$re, $bpm])
            if (preg_match($re.'u', $s)) return $bpm;
        return 110;
    }

    /** A key for a song that gave none (ACE-Step needs one): minor for sad or dark styles, else major. */
    public static function guessKey(string $style): string
    {
        return preg_match('/sad|melanch|dark|tense|sombr|triste|melanc|moody|minor|menor|noir|tragic|trág/u', mb_strtolower($style)) ? 'A minor' : 'C major';
    }

    /** "the style, the vocals, the arrangement": a comma list without repeated separators. */
    private static function join(array $parts, string $glue = ', '): string
    {
        $parts = array_values(array_filter(array_map(fn($p) => trim((string)$p, " ,.;\t\n"), $parts), fn($p) => $p !== ''));
        return implode($glue, $parts);
    }

    /**
     * The song in the form its model reads best, as the worker sends it to the model. $seconds: the length asked for;
     * $language: the code of the lyrics ('auto' lets the model read it); $quality: the model's quality (its planning for
     * YuE2, its kind of track for Stable Audio).
     * Returns the fields of the model (caption/tags, style, instructions, prompt; lyrics; parameters) and `shown`, the
     * text the details show of what went.
     */
    public static function prepare(string $engine, array $song, float $seconds, string $language, string $quality): array
    {
        $sections = self::sections($song['lyrics']);
        $instrumental = !empty($song['instrumental']) || !array_filter($sections, fn($s) => $s['lines']);
        $tempo = $song['bpm'] !== null ? $song['bpm'].' BPM' : '';
        switch ($engine) {
            case 'ace-step-15':
                $bpm = $song['bpm'] ?? self::guessBpm($song['style']);
                $key = $song['key'] ?? self::guessKey($song['style']);
                $parts = [];
                foreach ($sections as $s) {
                    [$kind, $n] = self::canon($s['tag']);
                    $parts[] = '['.$kind.($n !== null ? " $n" : '').($s['hint'] !== '' ? ' - '.$s['hint'] : '').']'.($s['lines'] ? "\n".implode("\n", $s['lines']) : '');
                }
                $lyrics = $instrumental ? ($parts && !array_filter($sections, fn($s) => $s['lines']) ? implode("\n\n", $parts) : '[Instrumental]') : implode("\n\n", $parts);
                $caption = self::join([$song['style'], $instrumental ? 'instrumental' : $song['vocal'], $song['arrangement']]);
                $out = ['tags'=>$caption, 'lyrics'=>$lyrics, 'bpm'=>$bpm, 'keyscale'=>$key, 'timesignature'=>$song['meter'] ?? '4',
                    'language'=>$language === 'auto' ? ($instrumental ? 'unknown' : 'en') : $language, 'duration'=>$seconds];
                $out['shown'] = "caption: $caption\nbpm: $bpm\nkeyscale: $key\ntimesignature: ".self::METERS[$out['timesignature']]."\nduration: ".round($seconds)."\nlanguage: {$out['language']}\n\nlyrics:\n$lyrics";
                return $out;
            case 'yue2':
                $parts = [];
                foreach ($sections as $s) $parts[] = '['.self::yueTag(self::canon($s['tag'])[0]).']'.($s['lines'] ? "\n".implode("\n", $s['lines']) : '');
                // Whatever the lyrics say tends to be sung: the hints of the parts go to the style, without their part.
                $hints = array_values(array_unique(array_filter(array_map(fn($s) => $s['hint'], $sections))));
                $style = self::join([$song['style'], $song['vocal'], $song['arrangement'], $tempo, $song['key'] ?? '', ...array_slice($hints, 0, 4)]);
                $lyrics = implode("\n\n", $parts);
                return ['style'=>$style, 'lyrics'=>$lyrics, 'abc'=>$quality, 'max_duration'=>$seconds, 'shown'=>"style: $style\n\nlyrics:\n$lyrics"];
            case 'minimax-music3':
                $global = self::join([$song['style'], $tempo, $song['key'] ?? '', $song['meter'] !== null ? self::METERS[$song['meter']].' time' : '']);
                $arrangement = [];
                if ($song['arrangement'] !== '') $arrangement[] = rtrim($song['arrangement'], '. ');
                foreach ($sections as $s) if ($s['hint'] !== '') { [$kind, $n] = self::canon($s['tag']); $arrangement[] = $kind.($n !== null ? " $n" : '').': '.$s['hint']; }
                $blocks = $song['vocal'] === '' && !$arrangement ? [rtrim($global, '.').'.']
                    : array_filter(['Global Metadata: '.rtrim($global, '.').'.', $song['vocal'] !== '' && !$instrumental ? 'Vocal Details: '.rtrim($song['vocal'], '.').'.' : '',
                        $arrangement ? 'Arrangement: '.implode('; ', $arrangement).'.' : '']);
                $caption = implode("\n", $blocks);
                // Every tag alone on its line, the lyric on the lines after it.
                $parts = [];
                foreach ($sections as $s) $parts[] = '['.self::minimaxTag(self::canon($s['tag'])[0]).']'.($s['lines'] ? "\n".implode("\n", $s['lines']) : '');
                $lyrics = $instrumental ? '(instrumental)' : implode("\n\n", $parts);
                return ['caption'=>$caption, 'lyrics'=>$lyrics, 'max_duration'=>$seconds, 'precision'=>$quality, 'shown'=>"instructions:\n$caption\n\ninput:\n$lyrics"];
            case 'stable-audio-3':
                $type = ['music'=>'Music', 'instrument'=>'Instrument', 'sfx'=>'SFX'][$quality] ?? 'Music';
                // Stability's guide: "TrackType: Music, VocalType: Instrumental" gives better, more coherent songs (it makes no words).
                $prompt = 'TrackType: '.$type.($type === 'Music' ? ', VocalType: Instrumental' : '').', '.self::join([$song['style'], $song['arrangement'], $type === 'SFX' ? '' : $tempo, $type === 'SFX' ? '' : ($song['key'] ?? '')]);
                return ['prompt'=>$prompt, 'seconds'=>$seconds, 'shown'=>$prompt];
        }
        throw new HttpError(422, t('Choose a music model.'));
    }

    /**
     * A song in the neutral form the lyric helper (MusicPrompt) and MCP clients may send as JSON: style as an object
     * (genre, mood, instruments, vocal, production, bpm, key, time_signature) and the lyrics as parts (tag, hint, lines),
     * turned into the fields of song().
     */
    public static function fromNeutral(array $j): array
    {
        $style = is_array($j['style'] ?? null) ? $j['style'] : ['genre'=>is_string($j['style'] ?? null) ? $j['style'] : ''];
        $list = static fn(mixed $v) => is_array($v) ? implode(', ', array_filter($v, 'is_string')) : (is_string($v) ? $v : '');
        $lyrics = [];
        foreach (is_array($j['sections'] ?? null) ? $j['sections'] : [] as $s) {
            if (!is_array($s)) continue;
            $tag = trim(is_string($s['tag'] ?? null) ? $s['tag'] : '');
            $hint = trim(is_string($s['hint'] ?? null) ? $s['hint'] : '');
            $lines = array_values(array_filter(array_map(fn($l) => trim((string)$l), is_array($s['lines'] ?? null) ? array_filter($s['lines'], 'is_string') : []), fn($l) => $l !== ''));
            $lyrics[] = ($tag !== '' ? '['.$tag.($hint !== '' ? " - $hint" : '').']' : '').($lines ? ($tag !== '' ? "\n" : '').implode("\n", $lines) : '');
        }
        if (!$lyrics && is_string($j['lyrics'] ?? null)) $lyrics[] = $j['lyrics'];
        $bpm = $style['bpm'] ?? ($j['bpm'] ?? null);
        return ['title'=>is_string($j['title'] ?? null) ? $j['title'] : '',
            'style'=>self::join([$list($style['genre'] ?? ''), $list($style['mood'] ?? ''), $list($style['instruments'] ?? ''), $list($style['production'] ?? ''), $list($style['scene'] ?? '')]),
            'vocal'=>$list($style['vocal'] ?? ($j['vocal'] ?? '')), 'arrangement'=>$list($j['arrangement'] ?? ''),
            'lyrics'=>implode("\n\n", $lyrics), 'instrumental'=>($j['instrumental'] ?? false) === true,
            'bpm'=>is_int($bpm) || (is_string($bpm) && ctype_digit($bpm)) ? (int)$bpm : null,
            'key'=>self::key($style['key'] ?? ($j['key'] ?? '')), 'meter'=>self::meter($style['time_signature'] ?? ($j['time_signature'] ?? ''))];
    }
}
