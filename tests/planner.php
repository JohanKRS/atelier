<?php
declare(strict_types=1);
// The text model the person chooses to plan prompts (Planner): Claude, GPT or Gemini in place of the image models' own
// planners, for pictures of the APIs and of the GPU, varied batches, the video helper and MCP. Fake transports only.
require dirname(__DIR__).'/app/bootstrap.php';
use Studio\{Crypto,Vault,Jobs,Users,HttpError,OpenAI,GeminiImages,Planner,Gpu,Images,Mcp,VideoPrompt};

$count=0;
function check(bool $condition,string $message): void { global $count; if(!$condition)throw new RuntimeException($message);$count++;echo "PASS $message\n"; }
function rejects(callable $fn,string $message,?int $status=null,?string $contains=null): void {
    try{$fn();}catch(Throwable $e){
        if($status!==null && (!$e instanceof HttpError || $e->status!==$status)) throw new RuntimeException($message.' (got '.get_class($e).': '.$e->getMessage().')');
        if($contains!==null && !str_contains($e->getMessage(),$contains)) throw new RuntimeException($message.' (message: '.$e->getMessage().')');
        check(true,$message);return;
    }
    throw new RuntimeException($message);
}
/** A fake transport (Stream::post) that plays the given answers in order and keeps every request. */
function player(array &$requests,array $answers): Closure {
    $n=0;
    return function(string $url,array $headers,array $body,Closure $onEvent,Closure $tick,int $timeout) use (&$requests,&$n,$answers): array {
        $requests[]=['url'=>$url,'body'=>json_decode(json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),true),'timeout'=>$timeout];
        $answer=$answers[$n++]??throw new RuntimeException('No more fake answers');
        if(isset($answer['status']))return $answer+['sent'=>true,'errno'=>0,'retry_after'=>null];
        foreach($answer as [$event,$data])$onEvent($event,$data);
        return ['status'=>200,'body'=>'','sent'=>true,'errno'=>0,'retry_after'=>null];
    };
}
/** Claude's streamed answer. */
function claude(string $text,string $stop='end_turn',string $model='claude-sonnet-5-5'): array {
    return [['message_start',['type'=>'message_start','message'=>['id'=>'m','model'=>$model,'role'=>'assistant','content'=>[],'usage'=>['input_tokens'=>2000,'output_tokens'=>1]]]],
        ['content_block_start',['type'=>'content_block_start','index'=>0,'content_block'=>['type'=>'text','text'=>'']]],
        ['content_block_delta',['type'=>'content_block_delta','index'=>0,'delta'=>['type'=>'text_delta','text'=>$text]]],
        ['content_block_stop',['type'=>'content_block_stop','index'=>0]],
        ['message_delta',['type'=>'message_delta','delta'=>['stop_reason'=>$stop,'stop_details'=>null],'usage'=>['output_tokens'=>600]]],['message_stop',['type'=>'message_stop']]];
}
/** GPT's streamed answer (Responses API). */
function gpt(string $text,string $model='gpt-6.2-sol'): array {
    $item=['type'=>'message','content'=>[['type'=>'output_text','text'=>$text]]];
    return [['response.output_text.delta',['type'=>'response.output_text.delta','delta'=>$text]],
        ['response.output_item.done',['type'=>'response.output_item.done','output_index'=>0,'item'=>$item]],
        ['response.completed',['type'=>'response.completed','response'=>['status'=>'completed','model'=>$model,'output'=>[$item],'usage'=>['input_tokens'=>900,'output_tokens'=>300]]]]];
}
/** Gemini's answer (Interactions API). */
function gemini(string $text): array {
    return ['status'=>200,'body'=>json_encode(['status'=>'completed','steps'=>[['type'=>'model_output','content'=>[['type'=>'text','text'=>$text]]]],'usage'=>['total_input_tokens'=>500,'total_output_tokens'=>100,'total_thought_tokens'=>40,'total_tokens'=>640]])];
}
/** A picture made by Nano Banana. */
function nano(string $bytes): array {
    return ['status'=>200,'body'=>json_encode(['id'=>'int_img','status'=>'completed','model'=>'gemini-nano-banana-2.1','steps'=>[['type'=>'model_output','content'=>[['type'=>'image','mime_type'=>'image/png','data'=>base64_encode($bytes)]]]],
        'usage'=>['total_input_tokens'=>1500,'total_output_tokens'=>1300,'total_tokens'=>2800,'output_tokens_by_modality'=>[['modality'=>'IMAGE','tokens'=>1120],['modality'=>'TEXT','tokens'=>180]]]],JSON_UNESCAPED_SLASHES)];
}
function png(int $w,int $h): string { $im=imagecreatetruecolor($w,$h); imagefill($im,0,0,imagecolorallocate($im,30,90,160)); ob_start(); imagepng($im); imagedestroy($im); return (string)ob_get_clean(); }
function dataUrl(int $w,int $h): string { return 'data:image/png;base64,'.base64_encode(png($w,$h)); }
function id(): string { return bin2hex(random_bytes(16)); }

$dir=sys_get_temp_dir().'/atelier-planner-'.bin2hex(random_bytes(6));
$key=random_bytes(32);
try{
    $vault=new Vault($dir);$users=new Users($vault);
    $owner=$users->create('Pessoal','test-password-long-enough',$key,true);$vault->useOwner($owner['id']);
    $vault->setApiKey('sk-test-placeholder-for-unit-tests',$key);
    $jobs=new Jobs($vault,['api_timeout'=>60,'max_parallel'=>4,'max_video_mb'=>50]);
    $bytes=png(64,64);
    $spendOf=function(string $job)use($vault,$key):array{$q=$vault->db->prepare('SELECT data FROM spend WHERE job_id=?');$q->execute([$job]);$v=$q->fetchColumn();
        return $v===false?[]:array_map(fn($e)=>[$e['model'],$e['kind'],$e['effort']??null,isset($e['cost'])&&$e['cost']>0],json_decode(Crypto::open((string)$v,$key,"spend:$job"),true)['entries']);};

    // ---------------------------------------------------------------------------------------------------------------
    // Which models can plan
    check(Planner::choice('')===''&&Planner::choice(null)===''&&Planner::choice('auto')==='','no choice, or auto, leaves the planning to the image model\'s own planner');
    check(Planner::choice('claude-opus-5-5')==='claude-opus-5-5'&&Planner::provider('gpt-6.2-sol')==='openai'&&Planner::provider('gemini-4-neon')==='gemini'&&Planner::provider('claude-fable-5-2')==='claude','any text model the writer lists can plan, from its provider');
    rejects(fn()=>Planner::choice('gpt-image-2'),'an image model does not plan',422);
    rejects(fn()=>Planner::choice(['claude-opus-5-5']),'a planner is a model\'s id',422);
    check(Planner::label('claude-opus-5-5')==='Claude Opus 5.5'&&Planner::label('nothing')==='nothing','it is named as the writer names it');
    check(Images::options(['planner'=>'gemini-3.8-flash'])['planner']==='gemini-3.8-flash'&&Images::options([])['planner']===''
        &&Images::options(['model'=>'gemini-nano-banana-2.1','planner'=>'gpt-6.2-sol'])['planner']==='gpt-6.2-sol'&&Images::options(['model'=>'minimax-h3-image','planner'=>'claude-sonnet-5-5'])['planner']==='claude-sonnet-5-5','every image model keeps the planner chosen; none by default');
    rejects(fn()=>Images::options(['planner'=>'grok-5']),'an unknown one is refused',422);
    rejects(fn()=>$jobs->create(['id'=>id(),'prompt'=>'um farol','options'=>['thinking'=>'low','planner'=>'claude-opus-5-5']],$key),'planning with Claude needs the Claude key',422,'Claude');
    rejects(fn()=>$jobs->create(['id'=>id(),'prompt'=>'um farol','options'=>['n'=>2,'vary'=>true,'planner'=>'gemini-4-neon']],$key),'and the directions of a varied batch with Gemini, the Gemini key',422,'Gemini');
    $idle=$jobs->create(['id'=>id(),'prompt'=>'um farol','options'=>['planner'=>'claude-opus-5-5']],$key);
    check($idle[0]['status']==='queued','a request that plans nothing needs no key for it');
    $jobs->cancel($idle[0]['id'],$key);
    $vault->setClaudeKey('sk-ant-test',$key); $vault->setGeminiKey('gemini-test',$key);

    // ---------------------------------------------------------------------------------------------------------------
    // One planning call to each provider
    $requests=[];
    $planner=new Planner('claude-opus-5-5','sk-ant-test',60,player($requests,[claude('A lighthouse on a basalt cliff at dusk.','end_turn','claude-opus-5-5')]));
    [$text,$skipped,$paid]=$planner->planPrompt('Um farol como @1',[dataUrl(2400,1200)],'none');
    $body=$requests[0]['body'];
    check($text==='A lighthouse on a basalt cliff at dusk.'&&$skipped===null&&$body['model']==='claude-opus-5-5'&&$body['system']===OpenAI::PLAN_INSTRUCTIONS,'Claude plans with the same instructions as GPT-6 Sol');
    check($body['thinking']===['type'=>'adaptive']&&$body['output_config']['effort']==='low'&&$body['fallbacks']==='default','with adaptive thinking, effort none as low (it always thinks) and its fallbacks on');
    $picture=$body['messages'][0]['content'][0];
    $size=getimagesizefromstring(base64_decode($picture['source']['data']));
    check($picture['type']==='image'&&$picture['source']['media_type']==='image/jpeg'&&$size[0]===1024&&$size[1]===512,'it sees the pictures as JPEGs of up to 1024 px a side');
    check($paid['model']==='claude-opus-5-5'&&$paid['kind']==='planning'&&$paid['effort']==='none'&&$paid['cost']>0&&$paid['usage']['cost']>0&&$paid['usage']['model']==='claude-opus-5-5','what it cost is kept with the call');
    $requests=[];
    [$text,$skipped,$paid]=(new Planner('claude-sonnet-5-5','k',60,player($requests,[claude('','refusal')])))->planPrompt('x',[],'high');
    check($text===null&&$skipped==='refused'&&$paid['cost']>0&&$requests[0]['body']['output_config']['effort']==='high','a refusal leaves the prompt as written, and is paid');
    $requests=[];
    $r=(new Planner('gpt-6.2-astra','sk',60,player($requests,[gpt('{"variations": ["ao amanhecer", "sob a chuva", "à noite"]}','gpt-6.2-astra')])))->planVariations('Um farol',[],2,false);
    check($r['variations']===['ao amanhecer','sob a chuva']&&$requests[0]['body']['model']==='gpt-6.2-astra'&&$requests[0]['body']['reasoning']['effort']==='low'&&$requests[0]['body']['store']===false,'GPT plans the directions of a varied batch, as many as asked for');
    check(str_contains($requests[0]['body']['instructions'],'Answer with only a JSON object')&&$r['paid']['kind']==='variation'&&$r['usage']['cost']>0,'as JSON, paid as the planning of a batch');
    $requests=[];
    $r=(new Planner('gemini-4-neon','g',60,player($requests,[gemini("```json\n{\"variations\": [\"de frente\", \"de lado\"]}\n```")])))->planVariations('Um farol',[dataUrl(64,64)],2,true);
    check($r['variations']===['de frente','de lado']&&$requests[0]['body']['model']==='gemini-4-neon'&&isset($requests[0]['body']['generation_config']['thinking_level'])&&$requests[0]['body']['input'][0]['content'][1]['type']==='image','Gemini too, read inside a code fence, seeing the pictures');
    $requests=[];
    $r=(new Planner('gemini-3.8-flash','g',60,player($requests,[gemini('Sure! Here are some ideas.')])))->planVariations('Um farol',[],2,false);
    check($r['variations']===[]&&$r['paid']['cost']>0,'an answer with no directions gives none, paid all the same');

    // ---------------------------------------------------------------------------------------------------------------
    // GPT Image with a planner chosen
    $imageCalls=[];
    $api=new OpenAI('test',60,function($path,$body)use(&$imageCalls,$bytes){
        $imageCalls[]=[$path,$body];
        if($path==='/responses')throw new RuntimeException('GPT-6 Sol was asked to plan');
        return ['data'=>[['b64_json'=>base64_encode($bytes)]],'usage'=>['input_tokens'=>44,'output_tokens'=>1756,'input_tokens_details'=>['text_tokens'=>44,'image_tokens'=>0]]];
    });
    $requests=[];
    $pj=$jobs->withPlannerTransport(player($requests,[claude('A precise lighthouse prompt.','end_turn','claude-opus-5-5')]));
    $id=id(); $pj->create(['id'=>$id,'prompt'=>'um farol','options'=>['thinking'=>'none','planner'=>'claude-opus-5-5','previews'=>0]],$key);
    $out=$pj->run($id,$key,$api);
    $image=$vault->image($out['image_ids'][0],$key);
    check($out['status']==='completed'&&count($imageCalls)===1&&str_contains($imageCalls[0][1]['prompt'],'A precise lighthouse prompt.')&&$requests[0]['body']['model']==='claude-opus-5-5','Claude plans the prompt of GPT Image in place of GPT-6 Sol');
    check($image['planned_prompt']==='A precise lighthouse prompt.'&&$image['options']['planner']==='claude-opus-5-5'&&$image['planning_usage']['model']==='claude-opus-5-5'&&$image['planning_usage']['cost']>0,'the picture keeps who planned it and what that cost');
    check($spendOf($id)===[['claude-opus-5-5','planning','none',true],['gpt-image-2.6-flare','image',null,false]],'the planning is counted with the request, with its cost');
    $requests=[]; $imageCalls=[];
    $pj=$jobs->withPlannerTransport(player($requests,[claude('','refusal')]));
    $id=id(); $pj->create(['id'=>$id,'prompt'=>'um farol proibido','options'=>['thinking'=>'medium','planner'=>'claude-sonnet-5-5','previews'=>0]],$key);
    $out=$pj->run($id,$key,$api); $image=$vault->image($out['image_ids'][0],$key);
    check($out['status']==='completed'&&str_contains($imageCalls[0][1]['prompt'],'um farol proibido')&&$image['planning_skipped']==='refused'&&$image['planned_prompt']===null,'a refusal makes the picture with the prompt as written, and says so');
    // A varied batch, its directions planned by GPT-6.2 Astra.
    $requests=[]; $imageCalls=[];
    $pj=$jobs->withPlannerTransport(player($requests,[gpt('{"variations":["ao amanhecer","sob a chuva"]}','gpt-6.2-astra')]));
    $batch=$pj->create(['id'=>id(),'prompt'=>'um farol','options'=>['n'=>2,'vary'=>true,'thinking'=>'off','planner'=>'gpt-6.2-astra','previews'=>0]],$key);
    $done=[]; foreach($batch as $job)$done[]=$pj->run($job['id'],$key,$api);
    check(count($requests)===1&&$requests[0]['body']['model']==='gpt-6.2-astra'&&array_column($done,'status')===['completed','completed'],'the directions of a varied batch are planned once by the model chosen');
    check(str_contains($imageCalls[0][1]['prompt'],'Direction for this image: ao amanhecer')&&str_contains($imageCalls[1][1]['prompt'],'Direction for this image: sob a chuva'),'each picture gets its own');
    check(($vault->image($done[0]['image_ids'][0],$key)['variation_usage']['cost']??0)>0,'and the batch keeps what the directions cost');

    // ---------------------------------------------------------------------------------------------------------------
    // Nano Banana with a planner chosen
    $requests=[]; $nanoCalls=[];
    $pj=$jobs->withPlannerTransport(player($requests,[gpt('A lighthouse planned by GPT.')]));
    $id=id(); $pj->create(['id'=>$id,'prompt'=>'um farol','options'=>['model'=>'gemini-nano-banana-2.1','thinking'=>'low','planner'=>'gpt-6.2-sol']],$key);
    $out=$pj->run($id,$key,new GeminiImages('g',60,player($nanoCalls,[nano($bytes)])));
    $image=$vault->image($out['image_ids'][0],$key);
    check($out['status']==='completed'&&count($nanoCalls)===1&&str_contains(json_encode($nanoCalls[0]['body']),'A lighthouse planned by GPT.')&&$requests[0]['body']['reasoning']['effort']==='low','GPT plans the prompt of Nano Banana in place of Gemini 3.8 Flash');
    check($image['planning_usage']['model']==='gpt-6.2-sol'&&$spendOf($id)[0]===['gpt-6.2-sol','planning','low',true],'and is counted as GPT\'s');

    // ---------------------------------------------------------------------------------------------------------------
    // The GPU: the model chosen plans when the request is queued, in place of MiniMax's expander
    $gpu=new Gpu($vault); $gpu->issueToken($owner['id'],$key);
    $requests=[];
    $pj=$jobs->withPlannerTransport(player($requests,[claude("A lighthouse on a cliff at dusk, waves below.\n\n**Aspect ratio: 16:9**")]));
    $id=id(); $made=$pj->create(['id'=>$id,'prompt'=>'um farol','options'=>['model'=>'minimax-h3-image','thinking'=>'medium','planner'=>'claude-sonnet-5-5']],$key);
    check($made[0]['status']==='queued'&&$made[0]['runner']==='gpu'&&count($requests)===1&&$requests[0]['body']['output_config']['effort']==='medium'&&$requests[0]['timeout']<=Jobs::GPU_PLANNING_SECONDS,'a GPU picture is planned by the model chosen as it is queued, within the time of a web request');
    check(str_contains($requests[0]['body']['system'],'Aspect ratio: W:H'),'with size Auto, the model chosen picks the shape, as the expander did');
    $claimed=$jobs->claimGpu([],$key);
    check($claimed['id']===$id&&$claimed['options']['thinking']==='off'&&$claimed['options']['size']==='16x9'&&$claimed['options']['megapixels']===16.0,'the worker gets it with its expander off, in the shape chosen, at the megapixels of its quality');
    check(str_contains($claimed['prompt'],'A lighthouse on a cliff at dusk, waves below.')&&!str_contains($claimed['prompt'],'Aspect ratio'),'and the planned prompt, without the line of the shape');
    $upload=$jobs->startVideoUpload($id,strlen($bytes),0,$key); $vault->appendUpload($upload,0,$bytes,$key);
    $done=$jobs->finishVideo($id,$upload,['seed'=>7,'took'=>20],'',$key);
    $image=$vault->image($done['image_ids'][0],$key);
    check($image['planned_prompt']==='A lighthouse on a cliff at dusk, waves below.'&&$image['planning_skipped']===null&&$image['options']['size']==='auto'&&$image['planning_usage']['cost']>0,'the picture keeps the planned prompt, its size Auto and what the planning cost');
    check($spendOf($id)===[['claude-sonnet-5-5','planning','medium',true]],'the planning is the request\'s only cost');
    // Refused: MiniMax's expander plans on the GPU, as usual.
    $requests=[];
    $pj=$jobs->withPlannerTransport(player($requests,[claude('','refusal')]));
    $id=id(); $pj->create(['id'=>$id,'prompt'=>'um farol','options'=>['model'=>'minimax-h3-image','thinking'=>'low','planner'=>'claude-sonnet-5-5','size'=>'1024x1024']],$key);
    check(!str_contains($requests[0]['body']['system'],'Aspect ratio'),'a size chosen is kept: no shape to pick');
    $claimed=$jobs->claimGpu([],$key);
    check($claimed['options']['thinking']==='low'&&$claimed['options']['size']==='1024x1024'&&str_contains($claimed['prompt'],'um farol'),'when it refuses, the expander plans on the GPU');
    $upload=$jobs->startVideoUpload($id,strlen($bytes),0,$key); $vault->appendUpload($upload,0,$bytes,$key);
    $image=$vault->image($jobs->finishVideo($id,$upload,['planned_prompt'=>'An expanded lighthouse.'],'',$key)['image_ids'][0],$key);
    check($image['planned_prompt']==='An expanded lighthouse.'&&$image['planner_skipped']==='refused','and the details say who planned it');
    $requests=[];
    $again=$jobs->withPlannerTransport(player($requests,[claude('Another lighthouse.')]))->retry(id(),$id,null,$key)[0] ?? null;
    check($again!==null&&$again['status']==='queued'&&count($requests)===1&&$jobs->claimGpu([],$key)['options']['thinking']==='off','making it again plans again');
    $jobs->cancel($again['id'],$key);
    // A varied batch on the GPU: Gemini plans its directions once, before the pictures wait.
    $requests=[];
    $pj=$jobs->withPlannerTransport(player($requests,[gemini('{"variations":["ao amanhecer","sob a chuva"]}')]));
    $batch=$pj->create(['id'=>id(),'prompt'=>'um farol','options'=>['model'=>'minimax-h3-image','thinking'=>'off','planner'=>'gemini-4-neon','n'=>2,'vary'=>true]],$key);
    check(count($requests)===1&&$requests[0]['body']['model']==='gemini-4-neon'&&$batch[1]['variation']['label']==='sob a chuva','the directions of a GPU batch come from the model chosen');
    foreach($batch as $job)$jobs->cancel($job['id'],$key);

    // ---------------------------------------------------------------------------------------------------------------
    // What the planners cost on average, for the estimates
    $planners=json_decode(json_encode($vault->balance($key)['planners']),true);
    check(($planners['claude-sonnet-5-5']['medium']['calls']??0)===2&&abs($planners['claude-sonnet-5-5']['medium']['cost']-0.02)<1e-9&&($planners['claude-opus-5-5']['none']['calls']??0)===1&&($planners['gpt-6.2-astra']['variation']['calls']??0)===1,'the balance gives each planner\'s calls and cost, by effort and for batches');
    check(!isset($vault->balance($key)['planning']['none']),'apart from GPT-6 Sol\'s tokens');

    // ---------------------------------------------------------------------------------------------------------------
    // The video helper and MCP
    $requests=[];
    $helper=new VideoPrompt($vault,null,null,player($requests,[gemini('integrated_multimodal_description: [Shot 1] Rain.')]));
    $result=$helper->improve(['prompt'=>'chuva','model'=>'gemini-3.8-flash','options'=>['seconds'=>5]],$key);
    check($result['model']==='gemini-3.8-flash'&&$result['provider']==='gemini'&&$result['label']==='Gemini 3.8 Flash'&&$requests[0]['body']['model']==='gemini-3.8-flash','the video helper uses the text model chosen');
    $requests=[];
    $helper=new VideoPrompt($vault,player($requests,[claude('summary: rain','end_turn','claude-fable-5-2')]));
    $result=$helper->improve(['prompt'=>'chuva','model'=>'claude-fable-5-2','provider'=>'gpt','options'=>['seconds'=>5]],$key);
    check($result['model']==='claude-fable-5-2'&&$requests[0]['body']['model']==='claude-fable-5-2','the model wins over a provider');
    rejects(fn()=>$helper->improve(['prompt'=>'x','model'=>'gpt-image-2'],$key),'only text models',422);
    $requests=[];
    $result=(new VideoPrompt($vault,null,player($requests,[gpt('summary: rain')])))->improve(['prompt'=>'chuva','provider'=>'gpt','options'=>['seconds'=>5]],$key);
    check($result['model']==='gpt-6.2-sol'&&$result['label']==='GPT-6.2 Sol','a page from before asks by provider, and gets its usual model');
    $tools=array_column(Mcp::tools(),'inputSchema','name');
    check(in_array('auto',$tools['generate_image']['properties']['planner']['enum'],true)&&in_array('claude-opus-5-5',$tools['edit_image']['properties']['planner']['enum'],true),'MCP\'s generate_image and edit_image take a planner');
    check(in_array('gemini-4-neon',$tools['improve_video_prompt']['properties']['model']['enum'],true),'and improve_video_prompt a model');
} finally {
    if(is_dir($dir)){ $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST); foreach($it as $f)$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname()); rmdir($dir); }
}
echo "\n$count planning model checks passed. No real API calls.\n";
