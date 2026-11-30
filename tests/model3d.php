<?php
declare(strict_types=1);
// 3D models: the four open models and their options, the requests waiting for the GPU worker (only a GPU that holds the
// model takes one), the pictures it reads, the GLB or SPZ it sends back (an item of the library of its own kind, with a
// cover), the viewer's covers, tilts and saved views, and the MCP tools, with no GPU and no real API call.
require dirname(__DIR__).'/app/bootstrap.php';
use Studio\{Vault,Jobs,Users,HttpError,Gpu,Model3d,Mcp};

$count=0;
function check(bool $condition,string $message): void { global $count; if(!$condition)throw new RuntimeException($message);$count++;echo "PASS $message\n"; }
function rejects(callable $fn,string $message,?int $status=null,string $text=''): void {
    try{$fn();}catch(Throwable $e){
        if($status!==null && (!$e instanceof HttpError || $e->status!==$status)) throw new RuntimeException($message.' (got '.get_class($e).': '.$e->getMessage().')');
        if($text!=='' && !str_contains($e->getMessage(),$text)) throw new RuntimeException($message.' (said: '.$e->getMessage().')');
        check(true,$message);return;}
    throw new RuntimeException($message);
}
function png(int $w,int $h,array $rgb=[30,120,200]): string { $im=imagecreatetruecolor($w,$h); imagefill($im,0,0,imagecolorallocate($im,...$rgb)); ob_start(); imagepng($im); imagedestroy($im); return (string)ob_get_clean(); }
function jpegUrl(int $w,int $h): string { $im=imagecreatetruecolor($w,$h); ob_start(); imagejpeg($im); imagedestroy($im); return 'data:image/jpeg;base64,'.base64_encode((string)ob_get_clean()); }
function id(): string { return bin2hex(random_bytes(16)); }
/** A small binary glTF 2 (only its JSON chunk; nothing here draws it). */
function glb(): string {
    $json=json_encode(['asset'=>['version'=>'2.0'],'scenes'=>[['nodes'=>[]]]]); $json.=str_repeat(' ',(4-strlen($json)%4)%4);
    return 'glTF'.pack('VV',2,12+8+strlen($json)).pack('V',strlen($json)).'JSON'.$json;
}
/** A small SPZ: gzip, then Niantic's header (magic NGSP, version 2, the number of points). */
function spz(int $points): string { return gzencode(pack('VVVCCCC',0x5053474E,2,$points,0,12,0,0).str_repeat("\0",$points*19)); }

$dir=sys_get_temp_dir().'/atelier-3d-'.bin2hex(random_bytes(6));
$key=random_bytes(32);
try{
    $vault=new Vault($dir);$users=new Users($vault);
    $owner=$users->create('Pessoal','test-password-long-enough',$key,true);$vault->useOwner($owner['id']);
    $jobs=new Jobs($vault,['api_timeout'=>60,'max_parallel'=>4,'max_video_mb'=>50]);

    // ---------------------------------------------------------------------------------------------------------------
    // The models
    $engines=Model3d::engines();
    check(array_keys($engines)===['pixal3d','trellis2','idol','triposplat'],'four 3D models: Pixal3D, TRELLIS.2, Idol and TripoSplat');
    check($engines['pixal3d']['kind']==='mesh'&&$engines['trellis2']['format']==='glb'&&$engines['idol']['kind']==='splat'&&$engines['triposplat']['format']==='spz','two make meshes (GLB), two gaussian splats (SPZ)');
    check($engines['pixal3d']['gpu']['name']==='A100'&&$engines['trellis2']['gpu']['min_mb']>=38000&&$engines['idol']['gpu']['name']==='T4'&&$engines['triposplat']['gpu']['min_mb']<=15000,'the meshes need an A100 or a G4, the splats run on a T4');
    check(!array_filter($engines,fn($e)=>!$e['pros']||!$e['cons']||$e['best']===''||!str_contains($e['license'],'commercial')),'each with what it does best, pros, cons and a license that allows commercial use');
    check($engines['pixal3d']['views']===true&&!array_filter(['trellis2','idol','triposplat'],fn($id)=>$engines[$id]['views']),'only Pixal3D takes extra views');
    $shown=Model3d::shown();
    check($shown['engines']['idol']['gpu']==='T4'&&$shown['engines']['idol']['gpu_mb']===14000&&$shown['views']===['left','back','right']&&$shown['qualities']===['standard','high'],'the page sees the GPU by name, its memory apart, the views and the qualities');
    check(count(array_intersect(Gpu::workerEngines(),array_keys($engines)))===4,'the worker is told of them');
    check(Model3d::needs('idol')['name']==='T4'&&Model3d::needs('pixal3d','high')['name']==='A100','the GPU a request needs');
    $o=Model3d::options(['engine'=>'idol','quality'=>'high','seed'=>9]);
    check($o===['engine'=>'idol','quality'=>'high','seed'=>9,'kind'=>'splat','format'=>'spz','views'=>[]],'the options of a request, checked');
    check(Model3d::options([])['engine']==='pixal3d'&&Model3d::options(['quality'=>'ultra'])['quality']==='standard','Pixal3D at the standard quality unless asked');
    rejects(fn()=>Model3d::options(['engine'=>'sam3d']),'an unknown model is refused',422);
    rejects(fn()=>Model3d::options(['seed'=>-1]),'a negative seed is refused',422);
    rejects(fn()=>Model3d::options(['engine'=>'trellis2'],['back']),'extra views are only for Pixal3D',422,'Pixal3D');
    check(Model3d::type(glb())==='glb'&&Model3d::type(substr(spz(10),0,16))==='spz'&&Model3d::type("ply\nformat binary_little_endian 1.0")==='ply','a GLB, an SPZ and a PLY are known by their first bytes');
    check(Model3d::type('glTF'.pack('V',1).'xxxx')===null&&Model3d::type(png(4,4))===null&&Model3d::type('')===null,'a glTF 1, a picture or nothing is not');
    check(Model3d::mime('glb')==='model/gltf-binary'&&Model3d::mime('spz')==='application/octet-stream','the media type of each format');
    check(Model3d::title(['engine'=>'idol'],'  Um   gato ')==='Um gato in 3D (Idol)'&&Model3d::title(['engine'=>'pixal3d'])==='3D model (Pixal3D)','a model is named after its picture and what made it');

    // ---------------------------------------------------------------------------------------------------------------
    // A request: the picture it starts from and, for Pixal3D, extra views
    $front=$vault->importImage(png(96,128,[200,60,40]),'boneco.png',$key);
    $left=$vault->importImage(png(96,128,[40,200,60]),'esquerda.png',$key);
    $back=$vault->importImage(png(96,128,[40,60,200]),'costas.png',$key);
    $vault->editMeta($front['id'],'Boneco de pano','',$key);
    $mid=id();
    $created=$jobs->create3d(['id'=>$mid,'image_id'=>$front['id'],'engine'=>'pixal3d','quality'=>'high','views'=>['left'=>$left['id'],'back'=>$back['id']],'seed'=>42],$key)[0];
    check($created['status']==='queued'&&$created['runner']==='gpu'&&$created['kind']==='3d','a 3D model waits for the GPU');
    check($created['label']==='Boneco de pano in 3D (Pixal3D)'&&$created['prompt']===''&&$created['roles']===['front','left','back'],'it is named after the picture, with its views in order');
    check($created['parent_ids']===[$front['id'],$left['id'],$back['id']]&&$created['parent_id']===null&&$created['operation']==='3d','the pictures it starts from are its parents, not a version of one');
    check($jobs->create3d(['id'=>$mid,'image_id'=>$front['id']],$key)[0]['id']===$mid,'asking twice with the same id is one request');
    rejects(fn()=>$jobs->create3d(['id'=>id(),'image_id'=>$front['id'],'engine'=>'idol','views'=>['back'=>$back['id']]],$key),'Idol takes a single picture',422,'Pixal3D');
    rejects(fn()=>$jobs->create3d(['id'=>id(),'image_id'=>$front['id'],'views'=>['top'=>$back['id']]],$key),'the views are left, back and right',422);
    rejects(fn()=>$jobs->create3d(['id'=>id(),'image_id'=>id()],$key),'a picture that is not in the library is refused',404);
    rejects(fn()=>$jobs->create3d(['id'=>id(),'image_id'=>$front['id'],'album'=>id()],$key),'an album that does not exist is refused',404);

    // Only a GPU that holds the model takes it: a T4 leaves a mesh for an A100.
    check($jobs->claimGpu(['h3','idol'],$key)===null,'a worker without the model leaves it');
    check($jobs->claimGpu(['pixal3d'],$key,15360)===null,'a T4 does not take Pixal3D');
    $claim=$jobs->claimGpu(['pixal3d'],$key,81920);
    check($claim['id']===$mid&&$claim['kind']==='3d'&&$claim['images']===3&&$claim['roles']===['front','left','back'],'an A100 takes it, with how many pictures and which');
    check($claim['options']['engine']==='pixal3d'&&$claim['options']['quality']==='high'&&$claim['options']['seed']===42&&$claim['options']['views']===['left','back'],'and its options');
    $pic=$jobs->inputPicture($mid,'0',$key);
    check($pic['mime']==='image/png'&&$pic['bytes']===png(96,128,[200,60,40]),'the worker reads the front picture byte for byte');
    check($jobs->inputPicture($mid,'2',$key)['bytes']===png(96,128,[40,60,200]),'and each view in its place');
    rejects(fn()=>$jobs->inputPicture($mid,'3',$key),'and nothing past them',404);
    rejects(fn()=>$jobs->inputPicture($mid,'mask',$key),'a 3D request has no painted area',404);
    rejects(fn()=>$jobs->startVideoUpload($mid,Model3d::MAX_BYTES+1,0,$key),'a 3D file over 400 MB is refused');
    $up=$jobs->startVideoUpload($mid,strlen(glb()),0,$key); $vault->appendUpload($up,0,glb(),$key);
    $done=$jobs->finishVideo($mid,$up,['faces'=>200000,'vertices'=>100100,'seed'=>42,'took'=>310,'gpu'=>'NVIDIA A100-SXM4-80GB'],jpegUrl(512,512),$key);
    check($done['status']==='completed'&&count($done['image_ids'])===1,'the GLB comes back and the request is done');
    $model=$vault->model3d($done['image_ids'][0],$key);
    check($model['kind']==='3d'&&$model['format']==='glb'&&$model['mime']==='model/gltf-binary'&&$model['size']===strlen(glb()),'it is a 3D model of the library, a GLB');
    check($model['faces']===200000&&$model['vertices']===100100&&!isset($model['gaussians'])&&$model['engine']==='pixal3d'&&$model['made']['seconds']===310,'with its faces, vertices, model and time');
    check($model['title']==='Boneco de pano in 3D (Pixal3D)'&&$model['source_image']===$front['id']&&$model['views']===[['role'=>'left','id'=>$left['id']],['role'=>'back','id'=>$back['id']]],'its name and the pictures it was made from');
    check($model['poster']==='source'&&$model['width']===512&&$model['poster_mime']==='image/jpeg','a mesh\'s cover is the cut-out picture until the viewer draws it');
    check($model['tilt']===0&&$model['parent_id']===null&&$model['parent_ids']===[$front['id'],$left['id'],$back['id']],'it stands as made, in a pile of its own');
    $stream=''; $vault->streamVideo($model,0,$model['size']-1,$key,function(string $bytes) use (&$stream): bool { $stream.=$bytes; return true; });
    check($stream===glb(),'the file reads back byte for byte');
    check(str_starts_with($vault->bytes($model['id'],'thumb',$key),'RIFF'),'and its tile has a thumbnail');

    // The library: a kind of its own, with its own filter.
    $rows=$vault->library($key,['origin'=>'3d'])['items'];
    check(count($rows)===1&&$rows[0][0]===$model['id']&&($rows[0][4]&64)===64&&!($rows[0][4]&2),'the 3D filter lists it, marked as 3D');
    check(!in_array($model['id'],array_column($vault->library($key,['origin'=>'imported'])['items'],0),true),'not with the imported pictures');
    check(in_array($model['id'],array_column($vault->library($key,['search'=>'boneco'])['items'],0),true),'the search finds it by its name');
    check(!in_array($model['id'],array_column($vault->gallery($key,'',false,false,0,100,false,'image')['items'],'id'),true),'the picture picker leaves it out');
    rejects(fn()=>$vault->still($model['id'],$key),'a 3D model is not a picture to edit or start from',422,'Save a view');
    rejects(fn()=>$jobs->create3d(['id'=>id(),'image_id'=>$model['id']],$key),'nor to make another 3D model from');

    // The viewer: a cover, a tilt, views saved as pictures.
    $covered=$vault->setModelCover($model['id'],png(800,600),$key);
    check($covered['poster']==='view'&&$covered['width']===800&&$covered['poster_mime']==='image/png','a view the viewer drew becomes the cover');
    check($vault->bytes($model['id'],'full',$key)===png(800,600),'in place of the cut-out');
    rejects(fn()=>$vault->setModelCover($model['id'],'not a picture',$key),'a cover must be a picture',422);
    check($vault->setModelTilt($model['id'],90,$key)['tilt']===90,'the viewer stands it up a quarter turn, and it is kept');
    rejects(fn()=>$vault->setModelTilt($model['id'],45,$key),'only quarter turns',422);
    $view=$vault->viewImage(png(1024,768,[90,90,90]),$model['id'],$key);
    check($view['operation']==='view'&&$view['source']['model_id']===$model['id']&&$view['title']==='View of Boneco de pano in 3D (Pixal3D)','a saved view is a picture that links back to the model');
    check(Vault::origin($vault->image($view['id'],$key))==='imported'&&$vault->still($view['id'],$key)['id']===$view['id'],'it is an imported picture, to edit or start from');
    check(array_column($vault->modelViews($model['id'],$key),'id')===[$view['id']],'the model lists its saved views');
    rejects(fn()=>$vault->viewImage(png(64,64),$front['id'],$key),'a view is only of a 3D model',404);
    rejects(fn()=>$vault->model3d($front['id'],$key),'a picture is not a 3D model',404);

    // A splat on a T4, and a request the GPU could not make.
    $sid=id();
    $jobs->create3d(['id'=>$sid,'image_id'=>$view['id'],'engine'=>'idol','label'=>'Boneco splat'],$key);
    $c=$jobs->claimGpu(['idol','triposplat'],$key,15360);
    check($c['id']===$sid&&$c['options']['format']==='spz'&&$c['images']===1,'a T4 takes a splat');
    $up=$jobs->startVideoUpload($sid,strlen(spz(300)),0,$key); $vault->appendUpload($up,0,spz(300),$key);
    $splat=$vault->model3d($jobs->finishVideo($sid,$up,['gaussians'=>300,'seed'=>5],jpegUrl(256,256),$key)['image_ids'][0],$key);
    check($splat['format']==='spz'&&$splat['gaussians']===300&&$splat['poster']==='render'&&$splat['title']==='Boneco splat','the SPZ comes back with its gaussians, its render as the cover and the name asked for');
    $bad=id();
    $jobs->create3d(['id'=>$bad,'image_id'=>$front['id'],'engine'=>'triposplat'],$key); $jobs->claimGpu([],$key,23034);
    $up=$jobs->startVideoUpload($bad,16,0,$key);
    rejects(fn()=>$vault->appendUpload($up,0,str_repeat('x',16),$key),'a file of no known format is refused as it arrives',415);
    $up=$jobs->startVideoUpload($bad,strlen(png(8,8)),0,$key); $vault->appendUpload($up,0,png(8,8),$key);
    rejects(fn()=>$jobs->finishVideo($bad,$up,[],'',$key),'a picture is not a 3D model',415);
    $failed=$jobs->failVideo($bad,'CUDA out of memory',false,$key);
    check($failed['status']==='failed'&&str_contains($failed['error'],'could not make the 3D model')&&str_contains($failed['error'],'out of memory'),'a failure says what the GPU said');
    $again=$jobs->retry(id(),$bad,1,$key)[0];
    check($again['status']==='queued'&&$again['kind']==='3d'&&$again['options']['engine']==='triposplat','a failed 3D model can be made again');
    $jobs->claimGpu([],$key); $jobs->failVideo($again['id'],'',true,$key);
    check(str_contains($jobs->failVideo($again['id'],'',true,$key)['error'],'Cancelled'),'or cancelled while it is made');

    // ---------------------------------------------------------------------------------------------------------------
    // MCP: the same, for an assistant
    $mcp=new Mcp($vault,$jobs,$key,'https://example.test/',['api_timeout'=>60]);
    $tool=function(string $name,array $arguments) use ($mcp){
        $r=$mcp->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$arguments]]);
        if(isset($r['error'])) throw new RuntimeException("$name: ".$r['error']['message']);
        $r=$r['result']; $r['data']=json_decode($r['content'][0]['text'],true); return $r;
    };
    $failedTool=fn(array $r,string $text='')=>!empty($r['isError'])&&($text===''||str_contains($r['content'][0]['text'],$text));
    $names=array_column(Mcp::tools(),'name');
    foreach(['list_3d_models','make_3d','get_3d'] as $name) check(in_array($name,$names,true),"MCP offers $name");
    check(count($names)===count(array_unique($names)),'every tool name once');
    $init=$mcp->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>['protocolVersion'=>'2025-06-18']])['result'];
    check(str_contains($init['instructions'],'make_3d'),'the instructions tell the client about 3D');
    $list=$tool('list_3d_models',[])['data'];
    check(array_column($list['models'],'id')===['pixal3d','trellis2','idol','triposplat']&&$list['models'][2]['makes']==='gaussian splat (SPZ)'&&$list['models'][0]['smallest_gpu']==='A100'&&$list['gpu']['on']===false,'list_3d_models: what each makes, its GPU, and the GPU off');
    $made=$tool('make_3d',['image_id'=>$front['id'],'model'=>'trellis2','quality'=>'standard','title'=>'Boneco sólido'])['data'];
    check($made['request']['status']==='queued'&&$made['gpu_on']===false&&str_contains($made['note'],'Colab'),'make_3d puts it in line and says the GPU is off');
    check($failedTool($tool('make_3d',['image_id'=>$front['id'],'model'=>'idol','views'=>['back'=>$back['id']]]),'Pixal3D'),'make_3d keeps the views for Pixal3D');
    check($failedTool($tool('make_3d',['image_id'=>$model['id']]),'3D model'),'and starts only from a picture');
    $got=$tool('get_3d',['model_id'=>$model['id']]);
    $g=$got['data'];
    check($g['kind']==='3d'&&$g['format']==='glb'&&$g['model']==='Pixal3D'&&$g['quality']==='high'&&$g['faces']===200000&&$g['size_bytes']===strlen(glb()),'get_3d: what made it, its format, size and faces');
    check($g['made_from']===['front'=>$front['id'],'left'=>$left['id'],'back'=>$back['id']]&&array_column($g['saved_views'],'id')===[$view['id']]&&$g['cover']['kind']==='a view chosen in the app\'s viewer','the pictures it was made from, its saved views and its cover');
    check(($got['content'][1]['type']??'')==='image','with a picture of the cover');
    $link=$vault->linkKey(substr($g['download_url'],strpos($g['download_url'],'file=')+5));
    check($link[0]['kind']==='3d'&&$link[0]['id']===$model['id'],'its download link opens the model');
    check($failedTool($tool('get_3d',['model_id'=>$front['id']]),'not found'),'get_3d is only for 3D models');
    $listed=$tool('list_images',['kind'=>'3d'])['data'];
    $ids=array_column($listed['images']??$listed['items']??[],'id');
    check(in_array($model['id'],$ids,true)&&in_array($splat['id'],$ids,true)&&!in_array($front['id'],$ids,true),'list_images lists the 3D models apart');

    // Gone: the trash keeps it, deleting it removes its file.
    $vault->mark($splat['id'],'trash');
    check($vault->model3d($splat['id'],$key)['deleted']!==null,'a trashed model can still be seen in the trash');
    $vault->purge($splat['id']);
    rejects(fn()=>$vault->model3d($splat['id'],$key),'deleted, it is gone',404);
    check(!glob($dir.'/blobs/'.$splat['id'].'*'),'with its file');

    echo "\n$count 3D checks passed\n";
}finally{
    exec('rm -rf '.escapeshellarg($dir));
}
