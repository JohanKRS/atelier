<?php
declare(strict_types=1);
namespace Studio;

/**
 * 3D models over MCP (Mcp uses this trait): the open 3D models of the account's GPU on Colab, a model made from a
 * picture of the library as the page's "Make 3D" makes it, and a model with its file and cover. Text to 3D goes
 * through a picture: generate_image first (one whole object, plain background), then make_3d with it.
 */
trait McpModel3d
{
    /** @return list<array> the tools of this trait, after the audio ones */
    private static function model3dTools(): array
    {
        $engines = array_keys(Model3d::engines());
        $write = ['readOnlyHint'=>false,'destructiveHint'=>false,'idempotentHint'=>false,'openWorldHint'=>false];
        $read = ['readOnlyHint'=>true,'destructiveHint'=>false,'idempotentHint'=>true,'openWorldHint'=>false];
        $imageId = ['type'=>'string','pattern'=>'^[a-f0-9]{32}$'];
        return [
            ['name'=>'list_3d_models','title'=>'List 3D models','annotations'=>$read,
                'description'=>'The open 3D models of the account\'s GPU (Colab): what each makes (a mesh: a GLB with PBR textures for Blender, games, printing and AR; or a gaussian splat: an SPZ, '
                    .'the most faithful look, for splat viewers), what it is best at, its pros and cons, the smallest GPU it runs on, its license and its qualities. Also whether the GPU is on now and which. Read it before make_3d.',
                'inputSchema'=>['type'=>'object','properties'=>(object)[]]],
            ['name'=>'make_3d','title'=>'Make 3D','annotations'=>$write,
                'description'=>'A 3D model of a picture of the library, made by an open model on the account\'s GPU (Colab notebook), at no cost per model. Only while the notebook is on, which can\'t be done from here: '
                    .'until then the request waits in line. Returns at once with the request id; check_requests (with wait_seconds) shows when it is ready and get_3d gives the file. '
                    .'Best with one whole object or character, centered, on a plain background (the background is removed). From text: generate_image first with such a picture, then this. '
                    .'Pixal3D also takes extra views of the same object (left, back, right; a turnaround sheet cut into views works) for a better back side.',
                'inputSchema'=>['type'=>'object','properties'=>[
                    'image_id'=>$imageId + ['description'=>'The picture (the front view), from list_images or generate_image.'],
                    'model'=>['type'=>'string','enum'=>$engines,'description'=>'Default pixal3d (a mesh, needs an A100). idol and triposplat make splats and run on a T4. See list_3d_models.'],
                    'quality'=>['type'=>'string','enum'=>Model3d::QUALITIES,'description'=>'Default standard (a lighter file). high: as the official template (meshes: 1536 voxels, 4K textures, 700 thousand faces; splats: 1 million gaussians).'],
                    'views'=>['type'=>'object','description'=>'Pixal3D only: pictures of the same object seen from its left, back and right (any of them).',
                        'properties'=>['left'=>$imageId,'back'=>$imageId,'right'=>$imageId]],
                    'seed'=>['type'=>'integer','minimum'=>0,'description'=>'A seed, to make the same model again. Default: a new one.'],
                    'title'=>['type'=>'string','maxLength'=>160,'description'=>'A name for the model. Default: the picture\'s, with the model\'s.'],
                    'album_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$','description'=>'An album the model goes into.'],
                ],'required'=>['image_id']]],
            ['name'=>'get_3d','title'=>'Get 3D model','annotations'=>$read,
                'description'=>'A 3D model of the library: what made it (model, quality, the pictures), its format (glb or spz), size, faces or gaussians, a download link valid for 24 hours, its cover, and the views saved from it as images. '
                    .'The app\'s viewer turns it around and saves views as images (which edit_image and the video tools can use).',
                'inputSchema'=>['type'=>'object','properties'=>['model_id'=>$imageId + ['description'=>'The 3D model\'s id, from check_requests or list_images (kind 3d).'],
                    'include_cover'=>['type'=>'boolean','description'=>'Default true: a picture of the cover comes along.']],'required'=>['model_id']]],
        ];
    }

    /** One of this trait's tools, or null when the name is not one of them. */
    private function model3dCall(string $name, array $args): ?array
    {
        return match ($name) {
            'list_3d_models' => $this->models3d(),
            'make_3d' => $this->make3d($args),
            'get_3d' => $this->get3d($args),
            default => null,
        };
    }

    private function models3d(): array
    {
        $models = [];
        foreach (Model3d::shown()['engines'] as $id => $e)
            $models[] = ['id'=>$id,'makes'=>$e['kind'] === 'mesh' ? 'mesh (GLB with PBR textures)' : 'gaussian splat (SPZ)','name'=>$e['label'],'by'=>$e['by'],'best_at'=>$e['best'],
                'pros'=>$e['pros'],'cons'=>$e['cons'],'smallest_gpu'=>$e['gpu'],'gpu_memory_gb'=>round($e['gpu_mb'] / 1024),'download_gb'=>$e['download_gb'],'license'=>$e['license'],
                'qualities'=>$e['qualities'],'extra_views'=>$e['views']];
        $gpu = $this->gpuState();
        return self::answer(['models'=>$models,
            'gpu'=>['on'=>$gpu['on'],'name'=>$gpu['worker']['gpu'] ?? null,'memory_gb'=>isset($gpu['worker']['vram_gb']) && is_numeric($gpu['worker']['vram_gb']) ? round($gpu['worker']['vram_gb'] / 1024) : null,'note'=>$gpu['note']],
            'note'=>'A request waits for a GPU that holds its model: a mesh needs an A100 or a G4, a splat runs on a T4 or an L4 (in Colab: Runtime › Change runtime type).']);
    }

    private function make3d(array $args): array
    {
        $input = ['id'=>bin2hex(random_bytes(16)),'image_id'=>self::imageId($args),'engine'=>$args['model'] ?? 'pixal3d','quality'=>$args['quality'] ?? 'standard'];
        if (isset($args['seed'])) $input['seed'] = $args['seed'];
        if (isset($args['title'])) $input['label'] = self::text($args, 'title', 160);
        if (isset($args['views'])) {
            if (!is_array($args['views'])) throw new HttpError(422, 'views must be an object with left, back and right picture ids.');
            $input['views'] = array_map(fn($v) => is_string($v) ? $v : '', $args['views']);
        }
        $album = $this->albumId($args); if ($album !== null) $input['album'] = $album;
        $created = $this->jobs->create3d($input, $this->key);
        $on = $this->gpuOn();
        return self::answer(['request'=>$this->requestRow($created[0]),'gpu_on'=>$on,
            'note'=>$on ? 'The GPU is on: the 3D model is made in a few minutes (more the first time, while the model downloads). check_requests with this request id and wait_seconds shows when it is ready; get_3d then gives the file.'
                : 'Waiting for the GPU: the 3D model is made once the person starts the notebook in Colab (Settings › GPU). It can\'t be started from here. check_requests shows when it is ready.']);
    }

    private function get3d(array $args): array
    {
        $item = $this->vault->model3d(self::imageId($args, 'model_id'), $this->key);
        $o = is_array($item['options'] ?? null) ? $item['options'] : [];
        $engine = Model3d::engine((string)($item['engine'] ?? ''));
        $out = $this->describe($item, false) + ['kind'=>'3d','format'=>$item['format'],'model'=>$engine['label'] ?? null,'model_id'=>$item['engine'] ?? null,'quality'=>$o['quality'] ?? null,
            'size_bytes'=>(int)($item['size'] ?? 0),'favorite'=>(bool)$item['favorite'],'trashed'=>$item['deleted'] !== null,'made'=>$item['made'] ?? null,
            'made_from'=>['front'=>$item['source_image'] ?? null] + array_column(is_array($item['views'] ?? null) ? $item['views'] : [], 'id', 'role')]
            + array_filter(['faces'=>$item['faces'] ?? null,'vertices'=>$item['vertices'] ?? null,'gaussians'=>$item['gaussians'] ?? null], fn($v) => $v !== null)
            + ['cover'=>['size'=>(int)$item['width'].'×'.(int)$item['height'],'kind'=>['render'=>'a render of the model','view'=>'a view chosen in the app\'s viewer','source'=>'the cut-out picture it was made from (the app draws the model as its cover the first time it is opened)'][$item['poster'] ?? 'render'] ?? null]];
        if ($item['deleted'] === null) $out['saved_views'] = array_map(fn($v) => ['id'=>$v['id'],'created'=>gmdate('c', $v['created'])], $this->vault->modelViews($item['id'], $this->key));
        $content = [['type'=>'text','text'=>self::json($out)]];
        if (($args['include_cover'] ?? true) !== false) { try { $content[] = $this->preview($item); } catch (HttpError) { /* no cover */ } }
        return ['content'=>$content];
    }
}
