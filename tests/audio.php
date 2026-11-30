<?php
declare(strict_types=1);
// The Audio section: the voice and music models and their options, a song put in the form each model reads best, the
// requests waiting for the GPU worker, the track it sends back (kept like a video, out of the library of images),
// versions, sounds from the device and the editor's versions, covers made with the image generator, music albums and
// the lyric helper, with Claude played back by a fake transport.
require dirname(__DIR__).'/app/bootstrap.php';
use Studio\{Vault,Jobs,Users,HttpError,Gpu,Audio,Music,MusicPrompt,VideoPrompt};

$count=0;
function check(bool $condition,string $message): void { global $count; if(!$condition)throw new RuntimeException($message);$count++;echo "PASS $message\n"; }
function rejects(callable $fn,string $message,?int $status=null): void {
    try{$fn();}catch(Throwable $e){ if($status!==null && (!$e instanceof HttpError || $e->status!==$status)) throw new RuntimeException($message.' (got '.get_class($e).': '.$e->getMessage().')'); check(true,$message);return;}
    throw new RuntimeException($message);
}
function player(array &$requests,array $answers): Closure {
    $n=0;
    return function(string $url,array $headers,array $body,Closure $onEvent,Closure $tick,int $timeout) use (&$requests,&$n,$answers): array {
        $requests[]=['url'=>$url,'body'=>json_decode(json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),true)];
        $answer=$answers[$n++]??throw new RuntimeException('No more fake answers');
        foreach($answer as [$event,$data])$onEvent($event,$data);
        return ['status'=>200,'body'=>'','sent'=>true,'errno'=>0,'retry_after'=>null];
    };
}
function claudeSays(string $text): array {
    return [['message_start',['type'=>'message_start','message'=>['id'=>'m','model'=>'claude-sonnet-5-5','role'=>'assistant','content'=>[],'usage'=>['input_tokens'=>2000,'output_tokens'=>600]]]],
        ['content_block_start',['type'=>'content_block_start','index'=>0,'content_block'=>['type'=>'text','text'=>'']]],
        ['content_block_delta',['type'=>'content_block_delta','index'=>0,'delta'=>['type'=>'text_delta','text'=>$text]]],
        ['content_block_stop',['type'=>'content_block_stop','index'=>0]],
        ['message_delta',['type'=>'message_delta','delta'=>['stop_reason'=>'end_turn','stop_details'=>null],'usage'=>['output_tokens'=>600]]],['message_stop',['type'=>'message_stop']]];
}
/** A WAV of silence: $seconds at 8 kHz, mono, 16-bit. */
function wav(float $seconds): string {
    $data=str_repeat("\0\0",(int)(8000*$seconds));
    return 'RIFF'.pack('V',36+strlen($data)).'WAVEfmt '.pack('VvvVVvv',16,1,1,8000,16000,2,16).'data'.pack('V',strlen($data)).$data;
}
function png(int $w,int $h): string { $im=imagecreatetruecolor($w,$h); imagefill($im,0,0,imagecolorallocate($im,30,120,200)); ob_start(); imagepng($im); imagedestroy($im); return (string)ob_get_clean(); }
function id(): string { return bin2hex(random_bytes(16)); }

$dir=sys_get_temp_dir().'/atelier-audio-'.bin2hex(random_bytes(6));
$key=random_bytes(32);
try{
    $vault=new Vault($dir);$users=new Users($vault);
    $owner=$users->create('Pessoal','test-password-long-enough',$key,true);$vault->useOwner($owner['id']);
    $vault->setApiKey('sk-test-placeholder-for-unit-tests',$key);
    $jobs=new Jobs($vault,['api_timeout'=>60,'max_parallel'=>4,'max_video_mb'=>50]);
    $upload=function(string $bytes) use ($vault,$key): string { $id=$vault->startUpload(strlen($bytes),50*1048576); $vault->appendUpload($id,0,$bytes,$key); return $id; };

    // ---------------------------------------------------------------------------------------------------------------
    // The models
    $engines=Audio::engines();
    $voices=array_keys(array_filter($engines,fn($e)=>$e['mode']==='voice')); $music=array_keys(array_filter($engines,fn($e)=>$e['mode']==='music'));
    check($voices===['higgs-v3','voxcpm2','qwen3-tts','fish-drama3','zonos3-mini']&&$music===['ace-step-15','yue2','minimax-music3','stable-audio-3'],'five voice models and four music models');
    check(!array_filter($engines,fn($e)=>!$e['pros']||!$e['cons']||$e['best']===''||$e['license']===''),'each with what it does best, pros, cons and its license');
    check($engines['voxcpm2']['gpu']['name']==='T4'&&$engines['ace-step-15']['gpu']['name']==='T4'&&$engines['higgs-v3']['gpu']['name']==='L4','the small ones run on a T4, Higgs on an L4');
    check(Audio::needs('ace-step-15','xl')['name']==='L4'&&Audio::needs('ace-step-15','turbo')['name']==='T4'&&Audio::needs('minimax-music3','fp16')['min_mb']>=38000,'a quality can ask for a larger GPU');
    $shown=Audio::shown();
    check($shown['engines']['higgs-v3']['gpu']==='L4'&&!isset($shown['engines']['higgs-v3']['gpu']['min_mb'])&&isset($shown['languages']['pt'])&&in_array('C major',$shown['keys'],true),'the page sees the models without the GPU\'s numbers, with languages and keys');
    check(count(array_intersect(Gpu::workerEngines(),array_merge($voices,$music)))===9,'the worker is told of them');

    // ---------------------------------------------------------------------------------------------------------------
    // A song in the neutral form, and in each model's
    check(Music::key('D Major')==='D major'&&Music::key('Am')==='A minor'&&Music::key('F# minor')==='F# minor'&&Music::key('H')===null,'keys are read as the models name them');
    check(Music::meter('6/8')==='6'&&Music::meter('4')==='4'&&Music::meter('5/4')===null,'meters');
    $lyrics="[Intro - violão de nylon]\n\n[Verso 1]\nA rua acorda devagar\nO café ainda quente\n\n[Refrão - forte, coro]\nVolta pra mim (volta)\nAntes do sol se pôr\n\n[Ponte]\nE se o vento mudar\n\n[Refrão final]\nVolta pra mim (volta)\nAntes do sol se pôr";
    $s=Music::sections($lyrics);
    check(count($s)===5&&$s[0]['tag']==='Intro'&&$s[0]['hint']==='violão de nylon'&&$s[0]['lines']===[]&&$s[2]['hint']==='forte, coro'&&$s[1]['lines']===['A rua acorda devagar','O café ainda quente'],'lyrics are read as parts with their hints');
    check(Music::canon('Verso 1')===['Verse',1]&&Music::canon('Refrão final')===['Final Chorus',null]&&Music::canon('Pré-refrão')===['Pre-Chorus',null]&&Music::canon('Solo de guitarra')===['Guitar Solo',null],'part names in Portuguese become the models\' names');
    $ace=$engines['ace-step-15'];
    $song=Music::song(['title'=>'Volta','style'=>'MPB, bossa nova, nostalgic, nylon guitar, upright bass, brushed drums','vocal'=>'warm female vocal','lyrics'=>$lyrics,'bpm'=>92,'key'=>'A minor','meter'=>'4/4'],$ace);
    check($song['bpm']===92&&$song['key']==='A minor'&&$song['meter']==='4'&&$song['instrumental']===false,'a song keeps its tempo, key and meter');
    $p=Music::prepare('ace-step-15',$song,150,'pt','turbo');
    check(str_contains($p['lyrics'],"[Chorus - forte, coro]\nVolta pra mim (volta)")&&str_contains($p['lyrics'],"[Verse 1]\nA rua")&&str_contains($p['lyrics'],'[Final Chorus]'),'ACE-Step: the hint inside the tag, the parts by its names');
    check($p['tags']==='MPB, bossa nova, nostalgic, nylon guitar, upright bass, brushed drums, warm female vocal'&&$p['bpm']===92&&$p['keyscale']==='A minor'&&$p['timesignature']==='4'&&$p['language']==='pt'&&$p['duration']===150.0,'ACE-Step: the caption, and tempo, key, meter and language as parameters');
    $guessed=Music::prepare('ace-step-15',Music::song(['style'=>'sad piano ballad','lyrics'=>"[Verse]\nOne line"],$ace),60,'auto','turbo');
    check($guessed['bpm']===76&&$guessed['keyscale']==='A minor'&&$guessed['language']==='en','ACE-Step needs a tempo and key: guessed from the style when not given');
    $inst=Music::prepare('ace-step-15',Music::song(['style'=>'lo-fi hip hop','instrumental'=>true],$ace),60,'auto','turbo');
    check($inst['lyrics']==='[Instrumental]'&&str_ends_with($inst['tags'],'instrumental'),'an instrumental says so');
    $y=Music::prepare('yue2',Music::song(['style'=>'MPB, bossa nova','vocal'=>'warm female vocal','lyrics'=>$lyrics,'bpm'=>92],$engines['yue2']),180,'pt','full');
    check(!str_contains($y['lyrics'],'forte')&&!str_contains($y['lyrics'],'nylon')&&str_contains($y['lyrics'],"[Chorus]\nVolta pra mim")&&str_contains($y['lyrics'],"[Verse]\nA rua")&&!str_contains($y['lyrics'],'Final'),'YuE2: clean lyrics with its seven tags only');
    check(str_contains($y['style'],'warm female vocal')&&str_contains($y['style'],'92 BPM')&&str_contains($y['style'],'violão de nylon')&&str_contains($y['lyrics'],"\n\n[Bridge]"),'YuE2: the vocal, the tempo and the hints go to the style; a blank line between parts');
    rejects(fn()=>Music::song(['style'=>'rock','instrumental'=>true],$engines['yue2']),'YuE2 always sings',422);
    $m=Music::prepare('minimax-music3',Music::song(['style'=>'MPB, bossa nova','vocal'=>'warm female vocal, breathy','arrangement'=>'strings enter in the bridge','lyrics'=>$lyrics,'bpm'=>92,'key'=>'A minor'],$engines['minimax-music3']),150,'pt','int8');
    $lines=explode("\n",$m['caption']);
    check(count($lines)===3&&str_starts_with($lines[0],'Global Metadata: MPB, bossa nova, 92 BPM, A minor')&&str_starts_with($lines[1],'Vocal Details: warm female vocal')&&str_starts_with($lines[2],'Arrangement: strings enter in the bridge; Intro: violão de nylon; Chorus: forte, coro'),'MiniMax: a caption in three blocks');
    check(preg_match_all('/^\[[A-Za-z-]+\]$/m',$m['lyrics'])===5&&!str_contains($m['lyrics'],'forte')&&$m['precision']==='int8','MiniMax: each tag alone on its line, hints out of the lyrics');
    check(Music::prepare('minimax-music3',Music::song(['style'=>'ambient','instrumental'=>true],$engines['minimax-music3']),60,'auto','int8')['lyrics']==='(instrumental)','MiniMax: an instrumental');
    $sa=Music::song(['style'=>'cinematic drones','lyrics'=>"[Verse]\nignored",'bpm'=>70],$engines['stable-audio-3']);
    check($sa['lyrics']===''&&$sa['instrumental']===true,'Stable Audio keeps no lyrics');
    check(Music::prepare('stable-audio-3',$sa,30,'auto','music')['prompt']==='TrackType: Music, VocalType: Instrumental, cinematic drones, 70 BPM'&&Music::prepare('stable-audio-3',$sa,5,'auto','sfx')['prompt']==='TrackType: SFX, cinematic drones','Stable Audio: one prompt that starts with its kind of track');
    $n=Music::fromNeutral(['title'=>'Volta','style'=>['genre'=>'MPB','mood'=>'nostalgic','instruments'=>['nylon guitar','upright bass'],'vocal'=>'warm female vocal','bpm'=>92,'key'=>'a minor','time_signature'=>'4/4'],
        'sections'=>[['tag'=>'Intro','hint'=>'guitar','lines'=>[]],['tag'=>'Chorus','hint'=>'','lines'=>['Volta pra mim','Antes do sol']]]]);
    check($n['style']==='MPB, nostalgic, nylon guitar, upright bass'&&$n['vocal']==='warm female vocal'&&$n['bpm']===92&&$n['key']==='A minor'&&$n['meter']==='4'&&$n['lyrics']==="[Intro - guitar]\n\n[Chorus]\nVolta pra mim\nAntes do sol",'the neutral form (from the helper or MCP) becomes a song');
    rejects(fn()=>Music::song(['style'=>''],$ace),'a song needs a style',422);
    rejects(fn()=>Music::song(['style'=>'x','bpm'=>500],$ace),'a tempo is checked',422);
    rejects(fn()=>Music::song(['style'=>'x','key'=>'Q major'],$ace),'a key is checked',422);

    // ---------------------------------------------------------------------------------------------------------------
    // A voice in each model's form
    $v=fn(array $in)=>Audio::prepareVoice(Audio::options($in+['mode'=>'voice','text'=>'Oi, tudo bem?']));
    $h=$v(['engine'=>'higgs-v3','emotion'=>'amusement','delivery'=>'whisper','speed'=>'slow','direction'=>'a quiet library']);
    check($h['text']==='<|emotion:amusement|><|style:whispering|><|prosody:speed_slow|>Oi, tudo bem?'&&!isset($h['scene'])&&!str_contains($h['shown'],'quiet library'),'Higgs: tags at the start (it reads no direction in words)');
    $x=$v(['engine'=>'voxcpm2','voice'=>'design','design'=>'young woman, bright timbre','direction'=>'cheerful']);
    check($x['text']==='(young woman, bright timbre, cheerful)Oi, tudo bem?','VoxCPM2: the voice and the direction in parentheses before the text');
    $q=$v(['engine'=>'qwen3-tts','preset'=>'Serena','direction'=>'tired','delivery'=>'whisper','language'=>'pt']);
    check($q['instruct']==='tired Whisper.'&&$q['text']==='Oi, tudo bem?'&&$q['language_name']==='Portuguese'&&str_contains($q['shown'],'instruct: tired'),'Qwen3-TTS: an instruction apart, the language by name');
    $f=$v(['engine'=>'fish-drama3','emotion'=>'','delivery'=>'loud','direction'=>'excited']);
    check($f['text']==='[shouting, excited] Oi, tudo bem?','Fish: cues in brackets');
    $z=$v(['engine'=>'zonos3-mini','preset'=>'Portuguese/Leonor_pt_F_1','emotion'=>'happy','emotion_strength'=>2.0,'speed'=>'fast','language'=>'pt']);
    check($z['controls']===['emotions.happy'=>2.0,'delivery.tempo'=>1.0]&&$z['language_code']==='pt_br','ZONOS3: doses of emotion and tempo');
    rejects(fn()=>Audio::options(['mode'=>'voice','engine'=>'higgs-v3','text'=>'x','emotion'=>'happy']),'an emotion the model does not know',422);
    rejects(fn()=>Audio::options(['mode'=>'voice','engine'=>'voxcpm2','text'=>'x','voice'=>'design']),'a designed voice needs its description',422);
    rejects(fn()=>Audio::options(['mode'=>'voice','engine'=>'voxcpm2','text'=>'x','voice'=>'clone','consent'=>true]),'a clone needs the voice',422);
    rejects(fn()=>Audio::options(['mode'=>'voice','engine'=>'voxcpm2','text'=>'x','voice'=>'clone'],[['role'=>'voice']]),'a clone needs the consent',422);
    rejects(fn()=>Audio::options(['mode'=>'voice','engine'=>'higgs-v3','text'=>str_repeat('a',3001)]),'text within the model\'s length',422);
    rejects(fn()=>Audio::options(['mode'=>'music','engine'=>'higgs-v3','song'=>['style'=>'x']]),'a voice model does not make music',422);
    rejects(fn()=>Audio::options(['mode'=>'music','engine'=>'ace-step-15','song'=>['style'=>'x'],'seconds'=>700]),'a length within the model\'s',422);
    check(Audio::type(substr(wav(0.1),0,16))==='audio/wav'&&Audio::type("ID3\x04\0\0\0\0\0\0")==='audio/mpeg'&&Audio::type("fLaC\0\0\0\x22")==='audio/flac'&&Audio::type("\x89PNG\r\n\x1a\n")===null,'sound formats by their first bytes');

    // ---------------------------------------------------------------------------------------------------------------
    // A song for the GPU, and the track it sends back
    $sid=id();
    $made=$jobs->createAudio(['id'=>$sid,'mode'=>'music','engine'=>'ace-step-15','song'=>['title'=>'Volta','style'=>'MPB, bossa nova','vocal'=>'warm female vocal','lyrics'=>$lyrics,'bpm'=>92],'seconds'=>150],$key)[0];
    check($made['status']==='queued'&&$made['runner']==='gpu'&&$made['kind']==='audio'&&$made['operation']==='music','a song waits for the GPU');
    check($jobs->createAudio(['id'=>$sid,'mode'=>'music','engine'=>'ace-step-15','song'=>['style'=>'x']],$key)[0]['id']===$sid,'sending it again returns the same request');
    check($jobs->claimGpu(['h3','yue2'],$key)===null,'a worker without its model leaves it');
    $claimed=$jobs->claimGpu(['ace-step-15'],$key);
    check($claimed['kind']==='audio'&&$claimed['mode']==='music'&&$claimed['options']['prepared']['bpm']===92&&str_contains($claimed['options']['prepared']['lyrics'],'[Chorus - forte, coro]')&&$claimed['inputs']===[],'the worker gets the song in its model\'s form');
    $up=$jobs->startVideoUpload($sid,strlen(wav(2)),0,$key); $vault->appendUpload($up,0,wav(2),$key);
    $done=$jobs->finishVideo($sid,$up,['duration'=>2.0,'sample_rate'=>8000,'channels'=>1,'seed'=>7,'took'=>12,'gpu'=>'Tesla T4'],'',$key);
    $track=$vault->audio($done['image_ids'][0],$key);
    check($done['status']==='completed'&&$track['kind']==='audio'&&$track['mime']==='audio/wav'&&(float)$track['duration']===2.0&&$track['title']==='Volta'&&$track['engine']==='ace-step-15'&&$track['mode']==='music','it becomes a track with its title and model');
    check(str_starts_with((string)$track['sent'],'caption: MPB, bossa nova, warm female vocal')&&$track['options']['song']['lyrics']===$lyrics&&$track['made']['gpu']==='Tesla T4'&&$track['poster_mime']==='image/jpeg','it keeps the song as written, what the model got, and gets a plain cover');
    check($vault->audioBytes($track,$key)===wav(2),'its sound is kept whole');
    check($vault->library($key,['search'=>'','favorites'=>false,'trash'=>false,'origin'=>null,'hidden'=>false,'album'=>null,'group'=>false,'sort'=>'newest'])['items']===[],'the library of images never lists it');
    $list=$vault->tracks($key);
    check(count($list)===1&&$list[0]['id']===$track['id']&&$list[0]['lyrics']===true&&$list[0]['style']==='MPB, bossa nova'&&$list[0]['versions']===1,'the Audio section lists it');
    rejects(fn()=>$vault->still($track['id'],$key),'it is not a picture for the image models',422);

    // A new version: the lyrics edited and made again
    $vid=id();
    $edited=str_replace('Antes do sol se pôr','Antes da noite cair',$lyrics);
    $jobs->createAudio(['id'=>$vid,'mode'=>'music','engine'=>'ace-step-15','parent_id'=>$track['id'],'song'=>['title'=>'Volta','style'=>'MPB, bossa nova','lyrics'=>$edited],'seconds'=>150,'label'=>'Refrão novo'],$key);
    $c=$jobs->claimGpu([],$key); $up=$jobs->startVideoUpload($vid,strlen(wav(1)),0,$key); $vault->appendUpload($up,0,wav(1),$key);
    $v2=$vault->audio($jobs->finishVideo($vid,$up,['duration'=>1.0],'',$key)['image_ids'][0],$key);
    check($c['operation']==='version'&&$v2['parent_id']===$track['id']&&$v2['title']==='Refrão novo'&&$v2['operation']==='version','a version of the track, under it');
    $tree=$vault->lineage($v2['id'],$key);
    check(count($tree['nodes'])===2&&$tree['root']===$track['id']&&$tree['nodes'][1]['kind']==='audio','the versions form its tree');
    rejects(fn()=>$jobs->createAudio(['id'=>id(),'mode'=>'music','engine'=>'ace-step-15','op'=>'remix','song'=>['style'=>'x']],$key),'a remix needs the track it starts from',422);
    rejects(fn()=>$jobs->createAudio(['id'=>id(),'mode'=>'music','engine'=>'minimax-music3','op'=>'remix','source_id'=>$track['id'],'song'=>['style'=>'x']],$key),'only a model that remixes',422);
    $rid=id();
    $remix=$jobs->createAudio(['id'=>$rid,'mode'=>'music','engine'=>'ace-step-15','op'=>'remix','source_id'=>$track['id'],'strength'=>0.4,'song'=>['style'=>'synthwave','lyrics'=>$lyrics]],$key)[0];
    $c=$jobs->claimGpu([],$key);
    check($remix['operation']==='remix'&&$remix['parent_id']===$track['id']&&$c['inputs'][0]['role']==='source'&&$c['inputs'][0]['size']===strlen(wav(2))&&$c['options']['strength']===0.4,'a remix starts from the track, which the worker fetches');
    $media=$jobs->videoMedia($rid,0,$key);
    check($media['id']===$track['id'],'by its place in the request');
    $jobs->failVideo($rid,'out of memory',false,$key);

    // ---------------------------------------------------------------------------------------------------------------
    // Sounds from the device, and the editor's versions
    $ref=$vault->importAudio(['id'=>$upload(wav(3)),'name'=>'minha voz.wav','duration'=>3.0,'sample_rate'=>8000,'channels'=>1,'mode'=>'voice','transcript'=>'Esta é a minha voz.'],$key);
    check($ref['title']==='minha voz'&&$ref['operation']==='import'&&$ref['mode']==='voice'&&$ref['transcript']==='Esta é a minha voz.','a sound from the device, with the words it says');
    rejects(fn()=>$vault->importAudio(['id'=>$upload(png(4,4)),'duration'=>1],$key),'only sounds',415);
    $cut=$vault->importAudio(['id'=>$upload(wav(1)),'name'=>'x','duration'=>1.0,'parent_id'=>$track['id'],'label'=>'Cortada 0:00–0:01'],$key);
    check($cut['parent_id']===$track['id']&&$cut['operation']==='edit'&&$cut['title']==='Volta'&&$cut['label']==='Cortada 0:00–0:01'&&$cut['options']['song']['lyrics']===$lyrics&&$cut['mode']==='music','an edit is a version that keeps the song, so its lyrics can be reused');

    // A clone of one's own voice
    rejects(fn()=>$jobs->createAudio(['id'=>id(),'mode'=>'voice','engine'=>'higgs-v3','voice'=>'clone','voice_id'=>$ref['id'],'text'=>'Olá'],$key),'cloning asks for the consent',422);
    rejects(fn()=>$jobs->createAudio(['id'=>id(),'mode'=>'voice','engine'=>'higgs-v3','voice'=>'clone','voice_id'=>$cut['id'],'transcript'=>'','consent'=>true,'text'=>'Olá'],$key),'Higgs needs the words of the reference',422);
    $cid=id();
    $jobs->createAudio(['id'=>$cid,'mode'=>'voice','engine'=>'higgs-v3','voice'=>'clone','voice_id'=>$ref['id'],'consent'=>true,'text'=>'Olá, mundo.','emotion'=>'enthusiasm'],$key);
    $c=$jobs->claimGpu(['higgs-v3'],$key);
    check($c['mode']==='voice'&&$c['inputs'][0]['role']==='voice'&&$c['inputs'][0]['transcript']==='Esta é a minha voz.'&&$c['options']['prepared']['text']==='<|emotion:enthusiasm|>Olá, mundo.','the worker gets the reference with its words, and the text with the model\'s tags');
    $up=$jobs->startVideoUpload($cid,strlen(wav(1)),0,$key); $vault->appendUpload($up,0,wav(1),$key);
    $spoken=$vault->audio($jobs->finishVideo($cid,$up,['duration'=>1.0],'',$key)['image_ids'][0],$key);
    check($spoken['transcript']==='Olá, mundo.'&&$spoken['voice_of']===$ref['id']&&$spoken['operation']==='speech','a voice made keeps its words without the marks, and whose voice it is');
    $vault->updateAudio($ref['id'],'Minha voz','Esta é a minha voz, de novo.',$key);
    check($vault->audio($ref['id'],$key)['title']==='Minha voz'&&$vault->audio($ref['id'],$key)['transcript']==='Esta é a minha voz, de novo.','its title and words can change');

    // ---------------------------------------------------------------------------------------------------------------
    // Covers and posters from the image generator, and music albums
    $picture=$vault->importImage(png(64,64),'capa.png',$key);
    $covered=$vault->setAudioCover($track['id'],$picture['id'],$key);
    check($covered['cover_image']===$picture['id']&&$covered['poster_mime']==='image/png'&&$vault->bytes($track['id'],'full',$key)===png(64,64),'a picture of the gallery becomes its cover');
    check($vault->setAudioCover($track['id'],null,$key)['cover_image']===null&&$vault->bytes($track['id'],'full',$key)!==png(64,64),'and can be taken off');
    $vault->setAudioCover($track['id'],$picture['id'],$key);
    $kid=id();
    $jobs->createAudio(['id'=>$kid,'mode'=>'music','engine'=>'ace-step-15','parent_id'=>$track['id'],'song'=>['style'=>'MPB','lyrics'=>$lyrics]],$key); $jobs->claimGpu([],$key);
    $up=$jobs->startVideoUpload($kid,strlen(wav(1)),0,$key); $vault->appendUpload($up,0,wav(1),$key);
    $v3=$vault->audio($jobs->finishVideo($kid,$up,['duration'=>1.0],'',$key)['image_ids'][0],$key);
    check($v3['cover_image']===$picture['id']&&$vault->bytes($v3['id'],'full',$key)===png(64,64),'a new version keeps the cover chosen for its track');
    $prompt=Audio::coverPrompt($track,'poster');
    check(str_contains($prompt,'tall poster')&&str_contains($prompt,'"Volta"')&&str_contains($prompt,'MPB, bossa nova')&&str_contains($prompt,'A rua acorda devagar'),'the prompt of a poster comes from its title, style and lyrics');
    $cover=$jobs->create(['id'=>id(),'prompt'=>$prompt,'options'=>['model'=>'gpt-image-2'],'cover_for'=>['track'=>$track['id']]],$key)[0];
    $covers=array_values(array_filter($vault->albums($key),fn($a)=>$a['kind']==='covers'));
    check($cover['cover_for']===['track'=>$track['id']]&&count($covers)===1&&$cover['album']===$covers[0]['id']&&$cover['apart']===true&&$covers[0]['library']===false,'a cover request goes into the covers album, out of the library');
    $jobs->create(['id'=>id(),'prompt'=>'x','options'=>['model'=>'gpt-image-2'],'cover_for'=>['track'=>$v2['id']]],$key);
    check(count(array_filter($vault->albums($key),fn($a)=>$a['kind']==='covers'))===1,'always the same album');
    $album=$vault->createAlbum('Verão',$key,['kind'=>'music']);
    check($album['kind']==='music'&&$album['library']===true,'a music album');
    $vault->bulk('album-add',[$track['id'],$v2['id']],$album['id']);
    $a=array_values(array_filter($vault->albums($key),fn($x)=>$x['id']===$album['id']))[0];
    check($a['count']===2&&$a['cover']===$v2['id']&&$a['art']===null,'it holds tracks, its newest one as cover');
    $vault->setAlbumArt($album['id'],$picture['id'],$key);
    $a=array_values(array_filter($vault->albums($key),fn($x)=>$x['id']===$album['id']))[0];
    check($a['cover']===$picture['id']&&$a['art']===$picture['id'],'or a picture chosen for it');
    rejects(fn()=>$jobs->create(['id'=>id(),'prompt'=>'x','options'=>['model'=>'gpt-image-2'],'cover_for'=>['album'=>$covers[0]['id']]],$key),'a cover only for a music album',422);
    rejects(fn()=>$vault->setAlbumArt($covers[0]['id'],$picture['id'],$key),'only a music album has a cover of its own',422);
    $tracks=array_values(array_filter($vault->tracks($key),fn($t)=>in_array($album['id'],$t['albums'],true)));
    check(count($tracks)===2&&str_contains(Audio::albumPrompt('Verão',$tracks),'"Verão"'),'an album\'s cover prompt comes from its name and its tracks');
    $made=$jobs->createAudio(['id'=>id(),'mode'=>'music','engine'=>'stable-audio-3','song'=>['style'=>'rain'],'album'=>$album['id']],$key)[0];
    check($made['album']===$album['id'],'a song can go straight into an album');
    rejects(fn()=>$jobs->createAudio(['id'=>id(),'mode'=>'music','engine'=>'stable-audio-3','song'=>['style'=>'rain'],'album'=>$covers[0]['id']],$key),'only into a music album',422);

    // Made again after failing
    $again=$jobs->retry(id(),$rid,null,$key)[0];
    check($again['status']==='queued'&&$again['kind']==='audio'&&$again['inputs'][0]['id']===$track['id'],'a song that failed can be made again');

    // ---------------------------------------------------------------------------------------------------------------
    // The lyric helper
    $vault->setClaudeKey('sk-ant-test',$key);
    $neutral=json_encode(['title'=>'Maré','language'=>'pt','duration_s'=>140,'instrumental'=>false,'style'=>['genre'=>'samba-reggae','mood'=>'festive','instruments'=>['surdo','repinique'],'vocal'=>'powerful male vocal','bpm'=>104,'key'=>'G major','time_signature'=>'4/4'],
        'plan'=>'Verse 4x8, Chorus 4x7 AABB','sections'=>[['tag'=>'Verse 1','hint'=>'','lines'=>['A maré subiu','O tambor chamou']],['tag'=>'Chorus','hint'=>'group vocals','lines'=>['Vem pra roda','Vem dançar']]]],JSON_UNESCAPED_UNICODE);
    $requests=[];
    $helper=new MusicPrompt($vault,new VideoPrompt($vault,player($requests,[claudeSays("```json\n$neutral\n```")])));
    $r=$helper->write(['mode'=>'music','engine'=>'minimax-music3','request'=>'um samba-reggae sobre a maré','language'=>'pt','seconds'=>140],$key);
    check($r['song']['title']==='Maré'&&$r['song']['bpm']===104&&$r['song']['key']==='G major'&&str_contains($r['song']['lyrics'],"[Chorus - group vocals]\nVem pra roda")&&$r['plan']!==''&&$r['seconds']===140&&$r['provider']==='claude','the helper writes a song in the neutral form');
    $sent=$requests[0]['body']['messages'][0]['content'][0]['text'];
    check(str_contains($requests[0]['body']['system'],'FORM FIRST')&&str_contains($sent,'MiniMax Music 3')&&str_contains($sent,'Brazilian Portuguese')&&str_contains($sent,'Volta: MPB, bossa nova'),'it is told the model, the language and the earlier songs');
    $requests=[];
    $helper=new MusicPrompt($vault,new VideoPrompt($vault,player($requests,[claudeSays($neutral)])));
    $helper->write(['mode'=>'music','engine'=>'ace-step-15','request'=>'refrão mais forte','song'=>$track['options']['song']],$key);
    check(str_contains($requests[0]['body']['messages'][0]['content'][0]['text'],'The current song:')&&str_contains($requests[0]['body']['messages'][0]['content'][0]['text'],'A rua acorda devagar'),'a revision sends the current song');
    $requests=[];
    $helper=new MusicPrompt($vault,new VideoPrompt($vault,player($requests,[claudeSays('{"text":"<|emotion:enthusiasm|>Bom dia! <|sfx:laughter|>","direction":"bright"}')])));
    $r=$helper->write(['mode'=>'voice','engine'=>'higgs-v3','text'=>'bom dia','request'=>'animado, com uma risada'],$key);
    check($r['text']==='<|emotion:enthusiasm|>Bom dia! <|sfx:laughter|>'&&$r['direction']==='bright'&&str_contains($requests[0]['body']['messages'][0]['content'][0]['text'],'<|sfx:NAME|>'),'and prepares a voice\'s text with its model\'s marks');
    rejects(fn()=>(new MusicPrompt($vault,new VideoPrompt($vault,player($requests,[claudeSays('not json')]))))->write(['mode'=>'music','request'=>'x'],$key),'an answer that is not JSON is refused',502);
    rejects(fn()=>$helper->write(['mode'=>'music','engine'=>'ace-step-15','provider'=>'grok','request'=>'x'],$key),'only the account\'s providers',422);

    // ---------------------------------------------------------------------------------------------------------------
    // The file's own headers: a sound brought over MCP has no browser to measure it
    $probe=Audio::probe(wav(2.5));
    check($probe['duration']===2.5&&$probe['sample_rate']===8000&&$probe['channels']===1,'a WAV says its length, rate and channels');
    check(Audio::probe('ID3')['duration']===null&&Audio::probe('nothing')['duration']===null,'a file that says nothing gives nothing');

    // A worker only takes a sound its GPU holds
    foreach($jobs->list($key,'active',[]) as $j) if($j['status']==='queued') $jobs->cancel($j['id'],$key);
    $big=id(); $jobs->createAudio(['id'=>$big,'mode'=>'music','engine'=>'minimax-music3','quality'=>'fp16','song'=>['style'=>'pop','instrumental'=>true]],$key);
    check($jobs->claimGpu([],$key,22000)===null,'a song at full precision waits for a GPU larger than an L4');
    check($jobs->claimGpu([],$key,81000)['id']===$big,'and an A100 takes it');
    $jobs->failVideo($big,'test',true,$key);

    // ---------------------------------------------------------------------------------------------------------------
    // MCP: the Audio section with the same rules as the page
    $images=[];
    $api=new Studio\OpenAI('test',60,function($path,$body) use (&$images){ $images[]=$body; return ['data'=>[['b64_json'=>base64_encode(png(1024,1024))]],'usage'=>['total_tokens'=>10]]; });
    $mcp=new Studio\Mcp($vault,$jobs,$key,'https://example.test/',['api_timeout'=>60],$api);
    $tool=function(string $name,array $arguments) use ($mcp){
        $r=$mcp->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>$arguments]]);
        if(isset($r['error'])) throw new RuntimeException("$name: ".$r['error']['message']);
        $r=$r['result']; $r['data']=json_decode($r['content'][0]['text'],true); return $r;
    };
    $failed=fn(array $r,string $text='')=>!empty($r['isError'])&&($text===''||str_contains($r['content'][0]['text'],$text));
    $names=array_column(Studio\Mcp::tools(),'name');
    foreach(['list_audio_models','make_music','make_voice','improve_audio_prompt','list_audio','get_audio','import_audio','update_audio','edit_audio','make_audio_cover','set_audio_cover'] as $name) check(in_array($name,$names,true),"MCP offers $name");
    check(count($names)===count(array_unique($names))&&array_search('set_audio_cover',$names,true)<array_search('list_stories',$names,true),'the audio tools come before the stories\', every name once');
    $long=fn(string $name)=>Studio\Mcp::isLong(['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call','params'=>['name'=>$name,'arguments'=>[]]]);
    check($long('improve_audio_prompt')&&$long('make_audio_cover')&&!$long('make_music')&&!$long('list_audio'),'the calls that wait for a provider are streamed');
    $init=$mcp->handle(['jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>['protocolVersion'=>'2025-06-18']])['result'];
    check(str_contains($init['instructions'],'make_music')&&str_contains($init['instructions'],'list_audio_models'),'the instructions tell the client about the Audio section');

    $models=$tool('list_audio_models',[])['data'];
    check(count($models['models'])===9&&$models['models'][0]['id']==='higgs-v3'&&isset($models['models'][0]['marks']['sfx'])&&$models['gpu']['on']===false,'list_audio_models lists every model with what it takes, and the GPU off');
    check(count($tool('list_audio_models',['mode'=>'music'])['data']['models'])===4,'or only the music ones');

    $before=count($jobs->list($key,'active',[]));
    $song=['title'=>'Maré','style'=>'samba-reggae, festive, surdo','vocal'=>'powerful male vocal','lyrics'=>"[Verse 1]\nA maré subiu\n\n[Chorus - group vocals]\nVem pra roda",'bpm'=>104,'key'=>'G major'];
    $dry=$tool('make_music',['model'=>'minimax-music3','song'=>$song,'dry_run'=>true])['data'];
    check($dry['dry_run']===true&&str_contains($dry['sent'],'Global Metadata')&&str_contains($dry['sent'],"[Chorus]\n")&&count($jobs->list($key,'active',[]))===$before,'make_music with dry_run shows the song in the model\'s form and makes nothing');
    $made=$tool('make_music',['model'=>'ace-step-15','song'=>$song,'seconds'=>90])['data'];
    check($made['request']['status']==='queued'&&$made['request']['made_by']==='gpu'&&$made['gpu_on']===false&&str_contains($made['note'],'Colab'),'make_music puts a song in line for the GPU');
    $payload=fn(string $id)=>(fn()=>$this->find($id,$key)['payload'])->call($jobs);
    $q=$payload($made['request']['request_id']);
    check($q['kind']==='audio'&&$q['options']['song']['bpm']===104&&(float)$q['options']['seconds']===90.0&&$q['operation']==='music','with the song as the page sends it');
    check($failed($tool('make_music',['song'=>['lyrics'=>'x']]),'style'),'a song needs its style');
    check($failed($tool('make_music',['song'=>$song,'start_from'=>$track['id']]),'operation'),'start_from goes with operation');

    $voice=$tool('import_audio',['data'=>'data:audio/wav;base64,'.base64_encode(wav(3)),'name'=>'Minha voz','kind'=>'voice','transcript'=>'Olá, esta é a minha voz.'])['data'];
    check($voice["kind"]==="audio"&&(float)$voice["duration"]===3.0&&str_contains($voice['download_url'],'mcp.php?file='),'import_audio brings a sound, its length read from the file');
    check($vault->audio($voice['id'],$key)['transcript']==='Olá, esta é a minha voz.'&&$vault->audio($voice['id'],$key)['mode']==='voice','with its words and kind');
    check($failed($tool('import_audio',['data'=>base64_encode('not a sound at all')]),'MP3'),'anything else is refused');
    check($failed($tool('make_voice',['model'=>'higgs-v3','text'=>'Bom dia','clone_from'=>$voice['id']]),'permission'),'a clone needs the consent');
    $spoken=$tool('make_voice',['model'=>'higgs-v3','text'=>'Bom dia','clone_from'=>$voice['id'],'consent'=>true,'title'=>'Bom dia'])['data'];
    $q=$payload($spoken['request']['request_id']);
    check($q['options']['voice']==='clone'&&$q['media'][0]['id']===$voice['id']&&$q['media'][0]['transcript']==='Olá, esta é a minha voz.','make_voice clones the voice with its words');
    $dry=$tool('make_voice',['model'=>'qwen3-tts','text'=>'Bom dia','voice'=>'preset','preset'=>'Ryan','direction'=>'sleepy','dry_run'=>true])['data'];
    check(str_contains($dry['sent'],'instruct: sleepy'),'and shows a voice\'s direction where its model reads it');

    $listed=$tool('list_audio',[])['data'];
    check(in_array($voice['id'],array_column($listed['tracks'],'id'),true)&&count(array_filter($listed['tracks'],fn($t)=>$t['id']===$track['id']||$t['version_of']===$track['id']))<=1,'list_audio shows one row per song');
    check(count($tool('list_audio',['kind'=>'voice'])['data']['tracks'])<count($listed['tracks'])&&count($tool('list_audio',['all_versions'=>true])['data']['tracks'])>count($listed['tracks']),'filtered by kind, or with every version');
    check($tool('list_audio',['query'=>'minha voz'])['data']['tracks'][0]['id']===$voice['id'],'and searched by title');
    $got=$tool('get_audio',['track_id'=>$track['id']]);
    check($got['data']['song']['style']!==''&&count($got['data']['versions'])>1&&str_contains($got['data']['cover']['cover_prompt'],'album cover')&&($got['content'][1]['type']??'')==='image','get_audio gives the song, its versions, the cover\'s prompt and the cover');
    check($tool('update_audio',['track_id'=>$voice['id'],'title'=>'Voz do Johan'])['data']['title']==='Voz do Johan','update_audio renames');

    // An edit for the worker: ffmpeg, no model; a version that keeps the track's cover
    check($failed($tool('edit_audio',['track_id'=>$voice['id']]),'Change something'),'an edit must change something');
    check($failed($tool('edit_audio',['track_id'=>$voice['id'],'cut'=>'keep','start'=>2,'end'=>1]),'end after'),'a stretch must end after it starts');
    $edit=$tool('edit_audio',['track_id'=>$voice['id'],'cut'=>'keep','start'=>0.5,'end'=>2.5,'fade_out'=>0.3])['data'];
    check($edit['request']['status']==='queued'&&str_starts_with($edit['request']['prompt'],'Cut to 0:00–0:02, fade out 0'),'edit_audio puts the edit in line, named by what it does');
    foreach($jobs->list($key,'active',[]) as $j) if($j['status']==='queued'&&$j['id']!==$edit['request']['request_id']) $jobs->cancel($j['id'],$key);
    check($jobs->claimGpu(['higgs-v3'],$key)===null,'a worker without ffmpeg\'s edit leaves it');
    $c=$jobs->claimGpu(['edit'],$key,15000);
    check($c['options']['engine']==='edit'&&$c['options']['edit']['cut']==='keep'&&$c['options']['edit']['end']===2.5&&$c['options']['format']==='wav'&&$c['inputs'][0]['role']==='source','the worker gets the edit and the track');
    $up=$jobs->startVideoUpload($c['id'],strlen(wav(2)),0,$key); $vault->appendUpload($up,0,wav(2),$key);
    $cut=$vault->audio($jobs->finishVideo($c['id'],$up,['duration'=>2.0,'took'=>3,'gpu'=>'Tesla T4'],'',$key)['image_ids'][0],$key);
    check($cut['parent_id']===$voice['id']&&$cut['operation']==='edit'&&$cut['title']==='Voz do Johan'&&$cut['mode']==='voice'&&$vault->bytes($cut['id'],'full',$key)===$vault->bytes($voice['id'],'full',$key),'and the edit is a version with the track\'s title and cover');

    // Covers and music albums
    $album=$tool('create_album',['name'=>'Verão','music'=>true,'image_ids'=>[$track['id']]])['data'];
    check($vault->albumOrigin($album['album_id'],$key)['kind']==='music'&&$album['count']===1,'create_album with music true makes a music album');
    check(count($tool('list_audio',['album_id'=>$album['album_id']])['data']['tracks'])===1&&in_array($album['album_id'],array_column($tool('list_audio',[])['data']['music_albums'],'id'),true),'list_audio lists its tracks and the music albums');
    check($failed($tool('list_audio',['album_id'=>$vault->coversAlbum($key)]),'music album'),'only a music album');
    $cover=$tool('make_audio_cover',['album_id'=>$album['album_id'],'shape'=>'poster','quality'=>'low']);
    $sent=end($images);
    check(empty($cover['isError'])&&$cover['data']['requests'][0]['status']==='completed'&&$sent['size']==='1024x1536'&&str_contains($sent['prompt'],'poster for a music album titled "Verão"'),'make_audio_cover makes a poster for the album from its songs');
    $art=array_values(array_filter($vault->albums($key),fn($a)=>$a['id']===$album['album_id']))[0];
    check($art['art']===$cover['data']['requests'][0]['images'][0]['id'],'and it becomes the album\'s cover');
    check($failed($tool('make_audio_cover',[]),'track_id or album_id'),'a cover is for a track or an album');
    $pic=$vault->importImage(png(64,64),'capa.png',$key);
    check($tool('set_audio_cover',['track_id'=>$voice['id'],'image_id'=>$pic['id']])['data']['cover_image_id']===$pic['id'],'set_audio_cover uses a picture of the library');
    check($tool('set_audio_cover',['track_id'=>$voice['id']])['data']['cover_image_id']===null,'or goes back to a plain cover');

    // A track's download link plays like a video's
    $link=$vault->linkKey(substr($voice['download_url'],strpos($voice['download_url'],'file=')+5));
    check($link[0]['kind']==='audio'&&$vault->audioBytes($vault->audio($voice['id'],$link[1]),$link[1])===wav(3),'the download link opens the track');

    echo "\n$count audio checks passed\n";
}finally{
    exec('rm -rf '.escapeshellarg($dir));
}
