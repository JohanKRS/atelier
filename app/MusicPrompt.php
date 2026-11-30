<?php
declare(strict_types=1);
namespace Studio;

/**
 * The helper of the Audio section: one call to Claude, GPT or Gemini (with the account's own key, as the video prompt
 * helper) that writes or revises a song from what the person asked, in the neutral form of Music (the style in parts
 * and the lyrics as parts with hints), which the server then puts in the form of the model chosen. It also rewrites the
 * text of a voice with the marks its model reads (Higgs' tags, Fish's cues). Lyrics follow the research of 29/11/2026:
 * the form planned first, singable lines, the chorus written out each time, one central image, syllables counted.
 */
final class MusicPrompt
{
    public const SONG = <<<'TXT'
You write song lyrics and the style description for the music tab of Atelier, a private studio. You receive what the person asked (a new song, or a change to the song they already have), the music model that will sing it, the language, the length, and sometimes the current song. Answer with one JSON object and nothing else: no commentary, no markdown, no code fences.

THE JSON
{"title": "...", "language": "pt", "duration_s": 150, "instrumental": false,
 "style": {"genre": "...", "mood": "...", "instruments": ["...", "..."], "vocal": "...", "production": "...", "bpm": 96, "key": "A minor", "time_signature": "4/4"},
 "plan": "one line: the parts, lines per part, syllables per line, rhyme scheme and the chorus hook",
 "sections": [{"tag": "Intro", "hint": "nylon guitar", "lines": []}, {"tag": "Verse 1", "hint": "", "lines": ["...", "..."]}, {"tag": "Chorus", "hint": "full, group vocals", "lines": ["...", "..."]}]}

STYLE
A short list that starts with the genre: genre and subgenre (at most two or three, never in conflict), mood, three or four named instruments, the vocal (gender, timbre, one or two descriptors), production or mix, a scene or era when it helps: four to seven descriptors in all. Write the style in English, whatever the language of the lyrics. Never name an artist, a band or an existing song, and never ask for something by its absence ("no drums"): say what is there. Tempo, key and meter go in their own fields, as numbers and names ("A minor", "4/4"); the tempo is approximate.

FORM FIRST
Before writing, plan the parts (Intro, Verse 1, Pre-Chorus, Chorus, Verse 2, Bridge, Final Chorus, Outro…), how many lines each has, the syllables of each line and the rhyme scheme, and write that plan in "plan". Fit the amount of lyrics to the length: about four to eight lines a part and a part every twenty to thirty seconds; too many words make the singer rush, too few leave gaps.

THE LINES
Lines of six to ten syllables that can each be sung in one breath; parallel lines differ by at most two syllables. The chorus carries the hook and is written out word for word every time it comes (never "repeat chorus": it would be sung). Build the song on one central image with concrete details; no stacked adjectives, no mixed metaphors, no stock rhymes unless made fresh, no sentence running over the end of a part. Backing vocals go in parentheses at the end of a line: "não espera (não espera)". Performance and arrangement notes go in "hint" (short: "powerful", "whispered", "strings enter", "fade out"), never inside the lines. An instrumental part has a tag, a hint and no lines.

LANGUAGE
Write the lyrics in the language asked; when it is automatic, in the language the person wrote in. Count syllables the way that language is sung (Portuguese counts to the last stressed syllable).

CHANGES
When there is a current song and the person asks for a change ("make the chorus stronger", "a sadder second verse", "shorter"), change only what they asked and keep the rest word for word: same parts, same lines, same style. When they ask for a new song, write a new one, different from their earlier songs listed below in theme, image and hook.

BEFORE ANSWERING
Count the syllables of every line, check the rhymes, that the chorus is identical each time and that the lyrics fit the length. Fix what is off. Then return only the JSON.
TXT;

    public const VOICE = <<<'TXT'
You prepare text for a text-to-speech model of Atelier, a private studio. You receive what the person wants said (or the current text and a change to make), the model that will speak it and the marks that model reads. Answer with one JSON object and nothing else: {"text": "...", "direction": "..."}.

Keep the person's words: fix only what they ask, plus clear typos. Write numbers, abbreviations and symbols the way they are spoken in the text's language ("R$ 10" becomes "dez reais"). Break long sentences where a speaker would breathe. Put the model's marks (listed below, when it has any) only where they serve the delivery: an emotion where it starts, a laugh or a sigh where it happens, a pause before a turn. Never invent marks it doesn't list. "direction" is one short sentence, in English, of how the whole text is spoken (who, mood, pace), or "" when the marks already say it.
TXT;

    public function __construct(private Vault $vault, private ?VideoPrompt $calls = null) {}

    /**
     * Writes or revises. $input: mode (music or voice), engine, request (what the person asked), provider, and for a
     * song: song (the current one, Music::song's fields), language, seconds; for a voice: text, language.
     * @return array{song?:array,plan?:string,text?:string,direction?:string,provider:string,model:string,cost:float}
     */
    public function write(array $input, string $key): array
    {
        $calls = $this->calls ?? new VideoPrompt($this->vault);
        $providers = $calls->providers($key);
        $provider = (string)($input['provider'] ?? ($providers[0] ?? ''));
        if (!in_array($provider, $providers, true)) throw new HttpError(422, t('Add a Claude, OpenAI or Gemini key in Settings to use the helper.'));
        $mode = (string)($input['mode'] ?? 'music');
        if (!in_array($mode, Audio::MODES, true)) throw new HttpError(422, t('Choose voice or music.'));
        $id = (string)($input['engine'] ?? Audio::defaultEngine($mode));
        $engine = Audio::engine($id);
        if ($engine === null || $engine['mode'] !== $mode) throw new HttpError(422, $mode === 'voice' ? t('Choose a voice model.') : t('Choose a music model.'));
        $request = Audio::text($input['request'] ?? '', 4000);
        $language = (string)($input['language'] ?? 'auto');
        $languages = Audio::languages(); if (!isset($languages[$language])) $language = 'auto';
        $languageName = $language === 'auto' ? 'automatic (the language the person wrote in)' : ['pt'=>'Brazilian Portuguese', 'en'=>'English', 'es'=>'Spanish', 'fr'=>'French', 'it'=>'Italian',
            'de'=>'German', 'ja'=>'Japanese', 'ko'=>'Korean', 'zh'=>'Chinese', 'ru'=>'Russian'][$language];
        return $mode === 'voice' ? $this->voice($calls, $provider, $engine, $request, $input, $languageName, $key)
            : $this->song($calls, $provider, $engine, $id, $request, $input, $language, $languageName, $key);
    }

    private function song(VideoPrompt $calls, string $provider, array $engine, string $id, string $request, array $input, string $language, string $languageName, string $key): array
    {
        $current = is_array($input['song'] ?? null) ? $input['song'] : [];
        $hasCurrent = trim((string)($current['lyrics'] ?? '')) !== '' || trim((string)($current['style'] ?? '')) !== '';
        if ($request === '' && !$hasCurrent) throw new HttpError(422, t('Say what the song is about, or write a part of it first.'));
        $seconds = filter_var($input['seconds'] ?? $engine['default_seconds'], FILTER_VALIDATE_FLOAT);
        $seconds = $seconds === false ? (float)$engine['default_seconds'] : max($engine['seconds'][0], min($engine['seconds'][1], (float)$seconds));
        $model = match ($id) {
            'yue2' => 'YuE2: it always sings, so write lyrics; it reads only its seven tags (Intro, Verse, Pre-Chorus, Chorus, Interlude, Bridge, Outro) and puts the hints in the style.',
            'minimax-music3' => 'MiniMax Music 3: the vocal and the hints of the parts become the Vocal Details and Arrangement of its caption; parts: Intro, Verse, Pre-Chorus, Chorus, Post-Chorus, Bridge, Instrumental, Solo, Outro.',
            'stable-audio-3' => 'Stable Audio 3: it does not sing. Write no lyrics: set instrumental to true, sections to the instrumental parts only (tags and hints, no lines) and put everything in the style.',
            default => 'ACE-Step 1.5: hints inside the tags work well ([Chorus - powerful]); tempo, key and meter are honored as given.',
        };
        $lines = ["Model: $model", "Language of the lyrics: $languageName", 'Length: about '.(int)round($seconds).' seconds.'];
        if (($current['instrumental'] ?? false) === true) $lines[] = 'The person wants an instrumental (no vocals).';
        if ($hasCurrent) {
            $lines[] = "The current song:\n".json_encode(['title'=>$current['title'] ?? '', 'style'=>$current['style'] ?? '', 'vocal'=>$current['vocal'] ?? '', 'arrangement'=>$current['arrangement'] ?? '',
                'bpm'=>$current['bpm'] ?? null, 'key'=>$current['key'] ?? null, 'meter'=>$current['meter'] ?? null, 'lyrics'=>$current['lyrics'] ?? ''], JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        }
        // The person's earlier songs, so a new one comes out different.
        $earlier = [];
        foreach (array_slice(array_filter($this->vault->tracks($key), fn($t) => $t['mode'] === 'music' && $t['style'] !== ''), 0, 12) as $t) $earlier[] = '- '.$t['title'].': '.$t['style'];
        if ($earlier) $lines[] = "The person's earlier songs (title: style):\n".implode("\n", $earlier);
        $lines[] = "What the person asked:\n\"\"\"\n".($request !== '' ? $request : 'Improve the current song: tighten the lines and make the chorus memorable, keeping its idea.')."\n\"\"\"";
        [$answer, $used, $cost] = $calls->ask($provider, self::SONG, implode("\n\n", $lines), $key, 'music-prompt');
        $json = self::json($answer);
        $song = Music::fromNeutral($json);
        if (trim($song['style']) === '' && trim($song['lyrics']) === '') throw new HttpError(502, t('The helper gave back no song. Try again.'));
        // Kept within what the model takes; the person sees it before sending.
        try { $song = Music::song($song, $engine); } catch (HttpError) { /* shown as it came: the person fixes it */ }
        $seconds = filter_var($json['duration_s'] ?? null, FILTER_VALIDATE_INT);
        return ['song'=>$song, 'plan'=>is_string($json['plan'] ?? null) ? mb_substr($json['plan'], 0, 600) : '',
            'seconds'=>$seconds === false ? null : max($engine['seconds'][0], min($engine['seconds'][1], $seconds)),
            'language'=>is_string($json['language'] ?? null) && isset(Audio::languages()[$json['language']]) ? $json['language'] : $language,
            'provider'=>$provider, 'model'=>$used, 'cost'=>$cost];
    }

    private function voice(VideoPrompt $calls, string $provider, array $engine, string $request, array $input, string $languageName, string $key): array
    {
        $text = Audio::text($input['text'] ?? '', Audio::MAX_TEXT);
        if ($text === '' && $request === '') throw new HttpError(422, t('Write the text, or say what it should say.'));
        $marks = match ($engine['direction']) {
            'tags' => "Inline tags, each exactly as written: <|emotion:NAME|> with NAME one of ".implode(', ', $engine['tags']['emotion'])."; <|style:singing|>, <|style:shouting|>, <|style:whispering|>; <|sfx:NAME|> with NAME one of ".implode(', ', $engine['tags']['sfx'])."; <|prosody:NAME|> with NAME one of ".implode(', ', $engine['tags']['prosody']).'. A tag applies from where it is until another one changes it. The model reads nothing apart from the text, so leave "direction" empty.',
            'brackets' => 'Cues in square brackets anywhere in the text, such as '.implode(', ', array_map(fn($c) => "[$c]", $engine['tags']['cue'])).'; a cue applies to what follows it.',
            'parens' => 'No marks inside the text: how it is spoken goes only in "direction".',
            'instruct' => 'No marks inside the text: how it is spoken goes only in "direction", which the model reads as an instruction.',
            default => 'No marks inside the text: emotion and delivery are set apart and the model reads no direction, so leave "direction" empty.',
        };
        $lines = ['Model: '.$engine['label'], "Its marks: $marks", "Language: $languageName"];
        if ($text !== '') $lines[] = "The current text:\n\"\"\"\n$text\n\"\"\"";
        $lines[] = "What the person asked:\n\"\"\"\n".($request !== '' ? $request : 'Prepare this text to be spoken naturally, with the marks where they help.')."\n\"\"\"";
        [$answer, $used, $cost] = $calls->ask($provider, self::VOICE, implode("\n\n", $lines), $key, 'voice-prompt');
        $json = self::json($answer);
        $out = Audio::text($json['text'] ?? '', $engine['max_chars']);
        if ($out === '') throw new HttpError(502, t('The helper gave back no text. Try again.'));
        return ['text'=>$out, 'direction'=>mb_substr(trim((string)($json['direction'] ?? '')), 0, 400), 'provider'=>$provider, 'model'=>$used, 'cost'=>$cost];
    }

    /** The JSON object of an answer, even with text or code fences around it. */
    public static function json(string $answer): array
    {
        $text = trim(preg_replace('/\A```[a-z]*\s*|\s*```\z/', '', trim($answer)) ?? '');
        $start = strpos($text, '{'); $end = strrpos($text, '}');
        $json = $start === false || $end === false ? null : json_decode(substr($text, $start, $end - $start + 1), true);
        if (!is_array($json)) throw new HttpError(502, t('The helper did not answer in the expected form. Try again.'));
        return $json;
    }
}
