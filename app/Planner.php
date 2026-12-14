<?php
declare(strict_types=1);
namespace Studio;

/**
 * A text model the person chose to plan the prompts of pictures (Planejamento do prompt, the directions of a varied
 * batch) and to adapt the prompts of videos (the helper of the video window): any text model of the account's keys,
 * as the writer of the stories lists them (Catalog::writers): Claude, GPT or Gemini.
 *
 * Without a choice ('' in a request's options) each image API plans with its own (OpenAI::PLANNER for GPT Image,
 * GeminiImages::PLANNER for Nano Banana) and the GPU with MiniMax's expander, as before. A chosen model is paid to its
 * own provider, and what each call cost is kept with it.
 */
final class Planner
{
    public const PROVIDERS = ['claude', 'openai', 'gemini'];
    /** The side the pictures of a request are brought down to: the planner only needs to know what they show. */
    public const PICTURE_SIDE = 1024;

    /** The provider of a text model the app knows (its own tables and the newer ones the keys list), or null. */
    public static function provider(string $model): ?string
    {
        if ($model === '') return null;
        foreach (self::PROVIDERS as $p) if (Catalog::writer($p, $model) !== null) return $p;
        return null;
    }

    /** Whether a request's planner is one the app can use: none, or a known text model. */
    public static function known(mixed $value): bool { return $value === null || $value === '' || (is_string($value) && self::provider($value) !== null); }

    /** A planner as a request names it: '' for the image model's own, or a known text model's id. */
    public static function choice(mixed $value): string
    {
        if ($value === null || $value === '' || $value === 'auto') return '';
        if (!is_string($value) || self::provider($value) === null) throw new HttpError(422, t('Unknown planning model. Choose one of the text models in the list.'));
        return $value;
    }

    public static function label(string $model): string
    {
        $p = self::provider($model);
        return $p === null ? $model : (string)(Catalog::writer($p, $model)['label'] ?? $model);
    }

    /** The account's key for a provider ('' when there is none). */
    public static function secret(Vault $vault, string $key, string $provider): string
    {
        return match ($provider) { 'claude'=>$vault->claudeKey($key), 'gemini'=>$vault->geminiKey($key), default=>$vault->apiKey($key) };
    }

    public static function requireKey(Vault $vault, string $key, string $model): void
    {
        $provider = self::provider($model);
        if ($provider !== null && self::secret($vault, $key, $provider) !== '') return;
        $label = self::label($model);
        throw new HttpError(422, match ($provider) {
            'claude'=>t('Add the Claude key in Settings to plan with {model}.', ['model'=>$label]),
            'gemini'=>t('Add the Gemini key in Settings to plan with {model}.', ['model'=>$label]),
            default=>t('Add the OpenAI key in Settings to plan with {model}.', ['model'=>$label]),
        });
    }

    /**
     * The planner of a request, with the account's key. Null for none ('').
     * @param ?\Closure $transport same signature as Stream::post, for tests
     */
    public static function for(Vault $vault, string $key, string $model, int $timeout = 120, ?\Closure $transport = null): ?self
    {
        if ($model === '') return null;
        self::requireKey($vault, $key, $model);
        return new self($model, self::secret($vault, $key, (string)self::provider($model)), $timeout, $transport);
    }

    public readonly string $provider;

    public function __construct(public readonly string $model, private string $secret, private int $timeout = 120, private ?\Closure $transport = null)
    {
        $this->provider = self::provider($model) ?? throw new HttpError(422, t('Unknown planning model. Choose one of the text models in the list.'));
    }

    // =================================================================================================================
    // One call
    // =================================================================================================================

    /**
     * Sends the instructions, the text and small pictures (mime, data in base64) and returns the answer.
     * $effort: the app's reasoning level (none, low, medium, high, xhigh, max), as each provider takes it. $cancel returns
     * true when the owner cancelled.
     * @return array{text:string,model:string,usage:array,cost:float,state:string} state: completed, refused or incomplete
     */
    public function ask(string $instructions, string $text, array $pictures, string $effort, ?\Closure $cancel = null, int $maxTokens = 32000): array
    {
        $tick = static fn(): bool => $cancel !== null && $cancel() === true;
        return match ($this->provider) {
            'claude' => $this->claude($instructions, $text, $pictures, $effort, $tick, $maxTokens),
            'gemini' => $this->gemini($instructions, $text, $pictures, $effort, $tick, $maxTokens),
            default => $this->gpt($instructions, $text, $pictures, $effort, $tick, $maxTokens),
        };
    }

    /** The app's reasoning level as Claude's effort: thinking can't be turned off on its newest models, so none is low. */
    public static function claudeEffort(string $effort): string
    { return in_array($effort, ['low', 'medium', 'high', 'xhigh', 'max'], true) ? $effort : 'low'; }

    private function claude(string $instructions, string $text, array $pictures, string $effort, \Closure $tick, int $maxTokens): array
    {
        $content = array_map(fn($p) => ['type'=>'image', 'source'=>['type'=>'base64', 'media_type'=>$p['mime'], 'data'=>$p['data']]], $pictures);
        $content[] = ['type'=>'text', 'text'=>$text];
        $most = (int)(Catalog::writer('claude', $this->model)['max_tokens'] ?? $maxTokens);
        $body = ['model'=>$this->model, 'max_tokens'=>min($maxTokens, $most), 'system'=>$instructions, 'messages'=>[['role'=>'user', 'content'=>$content]],
            'thinking'=>['type'=>'adaptive'], 'output_config'=>['effort'=>self::claudeEffort($effort)], 'fallbacks'=>'default'];
        $answer = (new Claude($this->secret, $this->timeout, $this->transport))->send($body, static fn() => null, $tick);
        $out = '';
        foreach ($answer['content'] as $block) if (($block['type'] ?? '') === 'text') $out .= (string)($block['text'] ?? '');
        // A refused request the API moved to another model answers as that model: priced as it.
        $used = (string)($answer['model'] ?: $this->model);
        $used = Catalog::writer('claude', $used) !== null ? $used : $this->model;
        $state = match ($answer['stop_reason']) { 'refusal'=>'refused', 'max_tokens'=>'incomplete', default=>'completed' };
        return ['text'=>trim($out), 'model'=>$used, 'usage'=>$answer['usage'], 'cost'=>Claude::cost($used, $answer['usage']), 'state'=>$state];
    }

    private function gpt(string $instructions, string $text, array $pictures, string $effort, \Closure $tick, int $maxTokens): array
    {
        $content = array_map(fn($p) => ['type'=>'input_image', 'image_url'=>'data:'.$p['mime'].';base64,'.$p['data']], $pictures);
        $content[] = ['type'=>'input_text', 'text'=>$text];
        $body = ['model'=>$this->model, 'store'=>false, 'reasoning'=>['effort'=>$effort], 'max_output_tokens'=>$maxTokens, 'instructions'=>$instructions,
            'input'=>[['role'=>'user', 'content'=>$content]]];
        $answer = (new Gpt($this->secret, $this->timeout, $this->transport))->send($body, static fn() => null, $tick);
        $out = ''; $refused = false;
        // The answer's items come as objects (they can be sent back as they came): read as arrays.
        $items = json_decode(json_encode($answer['output'], JSON_THROW_ON_ERROR), true);
        foreach (is_array($items) ? $items : [] as $item) foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $c) {
            if (($c['type'] ?? '') === 'output_text') $out .= (string)($c['text'] ?? '');
            if (($c['type'] ?? '') === 'refusal') $refused = true;
        }
        $usage = json_decode(json_encode($answer['usage'] ?? [], JSON_THROW_ON_ERROR), true);
        $usage = is_array($usage) ? $usage : [];
        $state = $refused && trim($out) === '' ? 'refused' : ($answer['status'] !== 'completed' ? 'incomplete' : 'completed');
        return ['text'=>trim($out), 'model'=>$this->model, 'usage'=>$usage, 'cost'=>Gpt::cost($this->model, $usage), 'state'=>$state];
    }

    private function gemini(string $instructions, string $text, array $pictures, string $effort, \Closure $tick, int $maxTokens): array
    {
        $content = array_merge([['type'=>'text', 'text'=>$text]], array_map(fn($p) => ['type'=>'image', 'mime_type'=>$p['mime'], 'data'=>$p['data']], $pictures));
        $most = (int)(Catalog::writer('gemini', $this->model)['max_tokens'] ?? $maxTokens);
        $body = ['model'=>$this->model, 'store'=>false, 'system_instruction'=>$instructions, 'input'=>[['type'=>'user_input', 'content'=>$content]], 'safety_settings'=>Gemini::safety(),
            'generation_config'=>['thinking_level'=>Gemini::thinking($effort, $this->model), 'max_output_tokens'=>min($maxTokens, $most)]];
        $json = Gemini::call($this->secret, $body, $this->timeout, $this->transport, $tick);
        $out = '';
        foreach (is_array($json['steps'] ?? null) ? $json['steps'] : (is_array($json['outputs'] ?? null) ? [['type'=>'model_output', 'content'=>$json['outputs']]] : []) as $step) {
            if (!is_array($step) || ($step['type'] ?? '') !== 'model_output') continue;
            foreach (is_array($step['content'] ?? null) ? $step['content'] : [] as $c) if (is_array($c) && ($c['type'] ?? '') === 'text') $out .= (string)($c['text'] ?? '');
        }
        $raw = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $status = (string)($json['status'] ?? 'completed');
        $state = in_array($status, ['completed', 'requires_action'], true) ? 'completed' : 'incomplete';
        return ['text'=>trim($out), 'model'=>$this->model, 'usage'=>GeminiImages::textUsage($raw, $this->model), 'cost'=>Gemini::cost($this->model, $raw), 'state'=>$state];
    }

    // =================================================================================================================
    // Planning a picture's request
    // =================================================================================================================

    /**
     * What a call paid, as Vault::recordSpend keeps it and as the image keeps its planning (planning_usage): the usage
     * with the model and the cost, which the page shows.
     */
    public static function paid(array $answer, string $kind, ?string $effort): array
    {
        return ['model'=>$answer['model'], 'usage'=>['model'=>$answer['model'], 'cost'=>round($answer['cost'], 6)] + $answer['usage'], 'kind'=>$kind, 'effort'=>$effort, 'cost'=>$answer['cost']];
    }

    /**
     * The request rewritten as a precise visual prompt, with the instructions the image APIs' planners get.
     * $references: data URLs of the pictures sent, in order. $note: what goes after the request (the Limpar note).
     * @return array{0:?string,1:?string,2:array} the planned prompt, why there is none (refused or incomplete), what was paid
     */
    public function planPrompt(string $prompt, array $references, string $effort, string $note = '', ?\Closure $cancel = null, string $extra = ''): array
    {
        $answer = $this->ask(OpenAI::PLAN_INSTRUCTIONS.$extra, $note !== '' ? $prompt."\n\n".$note : $prompt, self::pictures($references), $effort, $cancel);
        $paid = self::paid($answer, 'planning', $effort);
        if ($answer['state'] === 'refused') return [null, 'refused', $paid];
        if ($answer['state'] !== 'completed' || $answer['text'] === '' || mb_strlen($answer['text']) > 32000) return [null, 'incomplete', $paid];
        return [$answer['text'], null, $paid];
    }

    /**
     * One direction per image of a varied batch, as the image APIs' planners give them. No directions (an answer that
     * could not be read) is an empty list: the call is paid all the same.
     * @return array{variations:list<string>,usage:array,paid:array}
     */
    public function planVariations(string $request, array $references, int $count, bool $edit, ?\Closure $cancel = null): array
    {
        $instructions = OpenAI::variationInstructions($count, $edit, (bool)$references)
            .' Answer with only a JSON object, with no other text and no code fence: {"variations": ["…", "…"]}.';
        $answer = $this->ask($instructions, "Request:\n".$request, self::pictures($references), 'low', $cancel, 8000);
        $paid = self::paid($answer, 'variation', 'low');
        $text = preg_replace('/\A\s*```(?:json)?\s*|\s*```\s*\z/i', '', $answer['text']) ?? $answer['text'];
        $json = json_decode($text, true);
        if (!is_array($json) && preg_match('/\{.*\}/s', $text, $m)) $json = json_decode($m[0], true);
        $variations = OpenAI::cleanVariations(is_array($json) ? ($json['variations'] ?? (array_is_list($json) ? $json : null)) : null);
        return ['variations'=>array_slice($variations, 0, $count), 'usage'=>$paid['usage'], 'paid'=>$paid];
    }

    /** The pictures of a request as the planner sees them: JPEGs of up to PICTURE_SIDE a side. Unreadable ones are left out. */
    public static function pictures(array $references): array
    {
        $out = [];
        foreach ($references as $url) {
            $p = is_string($url) ? self::small($url) : null;
            if ($p !== null) $out[] = $p;
        }
        return $out;
    }

    /** @return ?array{mime:string,data:string} */
    public static function small(string $url, int $side = self::PICTURE_SIDE): ?array
    {
        if (!preg_match('#\Adata:(image/(?:png|jpeg|webp));base64,(.+)\z#s', $url, $m)) return null;
        $src = @imagecreatefromstring((string)base64_decode($m[2], true)); if (!$src) return null;
        $w = imagesx($src); $h = imagesy($src); $scale = min(1, $side / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int)round($w * $scale)), max(1, (int)round($h * $scale)));
        // Transparent areas (Expandir's empty canvas) come out white.
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $src, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        ob_start(); imagejpeg($out, null, 85); $data = (string)ob_get_clean(); imagedestroy($src); imagedestroy($out);
        return $data === '' ? null : ['mime'=>'image/jpeg', 'data'=>base64_encode($data)];
    }
}
