<?php
declare(strict_types=1);
namespace Studio;

/**
 * 3D models made from a picture with open models on the account's GPU worker (Gpu: a notebook on Google Colab). Nothing
 * here calls a model: a request waits in line (runner 'gpu', kind '3d') until the worker takes it (Jobs::claimGpu), and
 * the worker sends the file back to the library, where it is an item of its own (Vault: kind '3d') that the page shows
 * in a 3D viewer.
 *
 * Two kinds of result, two models of each, all four from ComfyUI's official templates and under free licenses:
 * a mesh (GLB with PBR textures, which any 3D program, game engine or AR viewer opens) from Pixal3D or TRELLIS.2, and a
 * gaussian splat (SPZ: a cloud of soft colored points, the most faithful look, viewed in a splat viewer) from Idol or
 * TripoSplat. Text to 3D goes through a picture: the image generator makes it (one whole object, plain background), and
 * the picture becomes the model.
 */
final class Model3d
{
    /** What a model makes: a mesh (GLB) or a gaussian splat (SPZ). */
    public const KINDS = ['mesh', 'splat'];
    /** How much detail a request asks for. */
    public const QUALITIES = ['standard', 'high'];
    /** The most a 3D file made on the GPU may weigh. */
    public const MAX_BYTES = 400 * 1048576;
    /** The views Pixal3D's multi-view model takes besides the front one (the picture the request starts from). */
    public const VIEWS = ['left', 'back', 'right'];
    /** Quarter turns a model may be stood up with in the viewer (about its horizontal axis), in degrees. */
    public const TILTS = [0, 90, 180, 270];

    /**
     * The models, by id. Every one: kind (mesh or splat), format (glb or spz), label, by (who made it), gpu (the smallest
     * Colab GPU it runs on, the memory and compute capability the worker checks), download_gb (what it downloads the
     * first time), best, pros, cons, license, qualities (what each one changes), views (whether it takes extra views of
     * the object: Pixal3D's multi-view model).
     */
    public static function engines(): array
    {
        $gpu = static fn(string $name, int $mb, int $sm) => ['name'=>$name, 'min_mb'=>$mb, 'min_sm'=>$sm];
        $t4 = $gpu('T4', 14000, 75); $a100 = $gpu('A100', 38000, 80);
        $mesh = ['standard'=>t('Standard: 1024 voxels, 2K textures, up to 200 thousand faces (a lighter file, opens well on a phone)'),
            'high'=>t('Maximum: 1536 voxels, 4K textures, up to 700 thousand faces (as the official template; a heavy file)')];
        $splat = ['standard'=>t('Standard: 262 thousand gaussians (the model\'s own density)'),
            'high'=>t('Dense: 1 million gaussians (fuller surfaces, a file four times larger)')];
        return [
            'pixal3d'=>['kind'=>'mesh', 'format'=>'glb', 'label'=>'Pixal3D', 'by'=>'Tencent ARC', 'gpu'=>$a100, 'download_gb'=>9.3,
                'best'=>t('The most faithful to the picture: a textured mesh that keeps the shape and the details of what it sees.'),
                'pros'=>[t('Follows the picture closely, measuring its perspective first (MoGe)'), t('Takes extra views (left, back, right) for a better back side'),
                    t('A GLB with PBR textures, for Blender, games, printing and AR'), t('MIT: free use, commercial too')],
                'cons'=>[t('Needs an A100 or a G4'), t('Takes a few minutes'), t('The extra views download another 5 GB model the first time')],
                'license'=>t('MIT: free use, commercial too.'), 'views'=>true, 'qualities'=>$mesh],
            'trellis2'=>['kind'=>'mesh', 'format'=>'glb', 'label'=>'TRELLIS.2 (4B)', 'by'=>'Microsoft', 'gpu'=>$a100, 'download_gb'=>9.0,
                'best'=>t('Clean, solid meshes with good materials, also for what the picture doesn\'t show.'),
                'pros'=>[t('Invents a plausible back side when the picture shows only the front'), t('A GLB with PBR textures (color, metal, roughness)'),
                    t('MIT: free use, commercial too')],
                'cons'=>[t('Needs an A100 or a G4 (24 GB at least, officially)'), t('Less faithful to small details of the picture than Pixal3D')],
                'license'=>t('MIT: free use, commercial too.'), 'views'=>false, 'qualities'=>$mesh],
            'idol'=>['kind'=>'splat', 'format'=>'spz', 'label'=>'Idol', 'by'=>'Sperid Labs', 'gpu'=>$t4, 'download_gb'=>3.6,
                'best'=>t('The quickest and lightest: a gaussian splat of a character or object, on any GPU.'),
                'pros'=>[t('Runs on a T4 or an L4 (about 7 GB at the peak), in about a minute'), t('Splats look the most like the picture: soft hair, fur and fabric'),
                    t('A sharper fine-tune of TripoSplat for stylized characters and props'), t('Apache 2.0: free use, commercial too')],
                'cons'=>[t('A splat is not a mesh: to edit it in Blender or print it, use a mesh model'), t('New (October 2026): less tested')],
                'license'=>t('Apache 2.0: free use, commercial too.'), 'views'=>false, 'qualities'=>$splat],
            'triposplat'=>['kind'=>'splat', 'format'=>'spz', 'label'=>'TripoSplat', 'by'=>'VAST', 'gpu'=>$t4, 'download_gb'=>3.6,
                'best'=>t('The original splat model Idol comes from: realistic objects and scenes, on any GPU.'),
                'pros'=>[t('Runs on a T4 or an L4'), t('Better than Idol on realistic, photographed objects'), t('MIT: free use, commercial too')],
                'cons'=>[t('A splat is not a mesh: to edit it in Blender or print it, use a mesh model'), t('Less sharp than Idol on drawn characters')],
                'license'=>t('MIT: free use, commercial too.'), 'views'=>false, 'qualities'=>$splat],
        ];
    }

    public static function engine(string $id): ?array { return self::engines()[$id] ?? null; }

    /** The models as the page and MCP show them: the GPU by name, with its memory apart. */
    public static function shown(): array
    {
        $out = [];
        foreach (self::engines() as $id => $e) { $e['gpu_mb'] = $e['gpu']['min_mb']; $e['gpu'] = $e['gpu']['name']; $out[$id] = $e; }
        return ['engines'=>$out, 'qualities'=>self::QUALITIES, 'views'=>self::VIEWS];
    }

    /**
     * The GPU a request needs. The worker only takes requests that fit its GPU.
     * @return array{name:string,min_mb:int,min_sm:int}
     */
    public static function needs(string $engine, ?string $quality = null): array
    {
        return (self::engine($engine) ?? throw new HttpError(422, t('Choose a 3D model.')))['gpu'];
    }

    /**
     * A request's options, checked: engine, quality, seed (a whole number, or null for a random one) and the format of
     * the file it makes. $views: the roles of the extra views it sends (left, back, right).
     */
    public static function options(array $input, array $views = []): array
    {
        $engine = is_string($input['engine'] ?? null) ? $input['engine'] : 'pixal3d';
        $e = self::engine($engine) ?? throw new HttpError(422, t('Choose a 3D model.'));
        $quality = in_array($input['quality'] ?? null, self::QUALITIES, true) ? $input['quality'] : 'standard';
        $seed = $input['seed'] ?? null;
        if ($seed !== null && $seed !== '' && (!is_int($seed) || $seed < 0 || $seed > 2 ** 53)) throw new HttpError(422, t('The seed is a whole number from 0 up.'));
        if ($views && !$e['views']) throw new HttpError(422, t('{model} takes a single picture. Extra views are for Pixal3D.', ['model'=>$e['label']]));
        return ['engine'=>$engine, 'quality'=>$quality, 'seed'=>is_int($seed) ? $seed : null, 'kind'=>$e['kind'], 'format'=>$e['format'], 'views'=>array_values($views)];
    }

    /**
     * The format of a 3D file from its first bytes: a GLB (binary glTF 2), an SPZ (gzip, as Niantic's format is), or a PLY
     * (the plain gaussian splat format). Null for anything else.
     */
    public static function type(string $head): ?string
    {
        if (strlen($head) >= 8 && str_starts_with($head, 'glTF') && unpack('V', substr($head, 4, 4))[1] === 2) return 'glb';
        if (str_starts_with($head, "\x1F\x8B\x08")) return 'spz';
        if (str_starts_with($head, "ply\n") || str_starts_with($head, "ply\r\n")) return 'ply';
        return null;
    }

    /** The media type a 3D file is sent with. */
    public static function mime(string $format): string
    {
        return match ($format) { 'glb' => 'model/gltf-binary', default => 'application/octet-stream' };
    }

    /** The name of a model of the library, from what made it. */
    public static function title(array $options, string $from = ''): string
    {
        $label = self::engine((string)($options['engine'] ?? ''))['label'] ?? '3D';
        $from = mb_substr(trim(preg_replace('/\s+/u', ' ', $from) ?? ''), 0, 60);
        return $from === '' ? t('3D model ({model})', ['model'=>$label]) : t('{title} in 3D ({model})', ['title'=>$from, 'model'=>$label]);
    }
}
