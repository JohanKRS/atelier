<?php
declare(strict_types=1);
// One GPU for several accounts (GpuShares): an account offers its GPU, another says yes, and the first one's worker token
// then opens the second one's library key and takes its GPU requests, oldest first among both, each read and saved
// with its own account's key. Saying no, no longer offering, a new token and a token from before tokens had a key pair.
// No GPU and no real API calls. Run: php tests/gpu_shares.php
require dirname(__DIR__).'/app/bootstrap.php';
Studio\I18n::use('pt-BR');
use Studio\{Vault,Users,Jobs,Gpu,GpuShares,HttpError};

$count=0;
function check(bool $condition,string $message): void { global $count; if(!$condition)throw new RuntimeException($message);$count++;echo "PASS $message\n"; }
function refuses(callable $fn,int $status,string $message): void
{ try{$fn();}catch(HttpError $e){check($e->status===$status,$message);return;} throw new RuntimeException($message); }
function id(): string { return bin2hex(random_bytes(16)); }
function dataUrl(int $w,int $h): string { $im=imagecreatetruecolor($w,$h); ob_start(); imagepng($im); imagedestroy($im); return 'data:image/png;base64,'.base64_encode((string)ob_get_clean()); }

$dir=sys_get_temp_dir().'/atelier-gpu-shares-'.bin2hex(random_bytes(6));
try{
    $vault=new Vault($dir);$users=new Users($vault);$shares=new GpuShares($vault);$jobs=new Jobs($vault,['max_parallel'=>2]);
    // Johan runs the notebook; Trabalho allows password recovery (the default), Fechada turned it off.
    $hostKey=random_bytes(32);$host=$users->prepare($users->create('Johan','johan-password-long-enough',$hostKey,true),$hostKey);
    $guestKey=random_bytes(32);$guest=$users->prepare($users->create('Trabalho','work-password-long-enough',$guestKey),$guestKey);
    $closedKey=random_bytes(32);$closed=$users->create('Fechada','closed-password-long-enough',$closedKey);
    $closed=$users->setRecoverable($closed,$closedKey,false);
    $gpu=new Gpu($vault);
    $token=$gpu->issueToken($host['id'],$hostKey);
    [$tokenUser,$tokenKey,$box]=$gpu->openToken($token);
    check($tokenUser['id']===$host['id']&&$tokenKey===$hostKey&&is_string($box)&&strlen($box)===SODIUM_CRYPTO_BOX_KEYPAIRBYTES,'a new token opens its account and has a key pair of its own');
    $row=$vault->db->query('SELECT box_secret FROM gpu_workers')->fetch();
    check(strlen((string)$row['box_secret'])>SODIUM_CRYPTO_BOX_SECRETKEYBYTES&&!str_contains((string)$row['box_secret'],sodium_crypto_box_secretkey($box)),'its secret key is kept only sealed');
    check($gpu->resolveToken($token)[1]===$hostKey,'resolveToken still gives the account and its key');
    // What the notebook's worker serves besides its own account, opened with the token as it is now.
    $members=function() use (&$token,$shares,$gpu,$host): array { return $shares->members($host['id'],$gpu->openToken($token)[2]); };

    // Offering: nothing reaches the worker until the account says yes.
    refuses(fn()=>$shares->offer($host['id'],$host['id'],true),422,'an account does not share its GPU with itself');
    refuses(fn()=>$shares->offer($host['id'],id(),true),404,'nor with an account that does not exist');
    $shares->offer($host['id'],$guest['id'],true);$shares->offer($host['id'],$closed['id'],true);
    $offers=array_column($shares->offers($host['id']),null,'name');
    check(count($offers)===2&&$offers['Trabalho']['on']&&$offers['Trabalho']['state']==='ask'&&$offers['Fechada']['state']==='ask','the host sees each account it offers its GPU to, waiting for a yes');
    check($shares->received($guest['id'])[0]['name']==='Johan'&&$shares->received($guest['id'])[0]['state']==='ask','the account sees the offer');
    check($members()===[],'before a yes, the worker serves no other account');
    $vault->useOwner($guest['id']);
    check(!(new Gpu($vault))->hasToken(),'and an offer alone is no GPU for the account\'s pictures');
    $shares->prepare($guest['id'],$guestKey);
    check($members()===[],'not even after the account\'s next request: an offer is not a yes, whatever recovery allows');

    // Yes: the key is sealed for the token, and only the token opens it.
    $shares->answer($guest['id'],$guestKey,$host['id'],true);
    $m=$members();
    check(array_keys($m)===[$guest['id']]&&$m[$guest['id']]['key']===$guestKey&&$m[$guest['id']]['user']['name']==='Trabalho','after a yes, the worker opens the account\'s key with its token');
    check($shares->received($guest['id'])[0]['state']==='on'&&array_column($shares->offers($host['id']),'state','name')['Trabalho']==='on','both see it on');
    check((new Gpu($vault))->hasToken(),'and the account can ask the GPU for pictures');
    $sealed=(string)$vault->db->query("SELECT sealed FROM gpu_shares WHERE guest_id='".$guest['id']."'")->fetchColumn();
    $hostBox=sodium_crypto_box_keypair_from_secretkey_and_publickey(Studio\Crypto::open((string)$host['box_secret'],$hostKey,'box:'.$host['id']),(string)$host['box_public']);
    check(!str_contains($sealed,$guestKey)&&sodium_crypto_box_seal_open(substr($sealed,16),$hostBox)===false,'the host\'s own password and key pair don\'t open it: only the token does');
    $wrong=sodium_crypto_box_keypair();
    check($shares->members($host['id'],$wrong)===[],'a key pair other than the token\'s opens nothing');

    // The worker takes the oldest request of the two accounts, each read with its own key.
    $vault->useOwner($host['id']);
    $hostJob=$jobs->createVideo(['id'=>id(),'prompt'=>'O barco do Johan','options'=>['seconds'=>5]],$hostKey)[0]['id'];
    $vault->useOwner($guest['id']);
    $vault->db->prepare('UPDATE jobs SET created=created-100 WHERE id=?')->execute([$hostJob]);
    $guestJob=$jobs->createVideo(['id'=>id(),'prompt'=>'A chuva do Trabalho','options'=>['seconds'=>5],'inputs'=>[['kind'=>'image','role'=>'key','at'=>0,'data'=>dataUrl(32,24)]]],$guestKey)[0]['id'];
    $all=[$host['id']=>['user'=>$host,'key'=>$hostKey]]+$members();
    check($jobs->queuedEnginesFor($all)===['h3']&&$jobs->recentEngineFor($all)==='h3','the worker knows the models waiting in both accounts');
    check($jobs->gpuOwner($guestJob)===$guest['id']&&$jobs->gpuOwner($hostJob)===$host['id']&&$jobs->gpuOwner(id())===null,'each request has its account');
    $first=$jobs->claimGpuFor(['h3'],$all);
    check($first['id']===$hostJob&&$first['prompt']==='O barco do Johan'&&$vault->owner()===$host['id'],'the oldest request goes first, whatever account it is of');
    $second=$jobs->claimGpuFor(['h3'],$all);
    check($second['id']===$guestJob&&$second['prompt']==='A chuva do Trabalho'&&$vault->owner()===$guest['id']&&str_starts_with($second['inputs'][0]['data'],'data:image/png'),'then the other account\'s, read with its own key, with its pictures');
    check($jobs->claimGpuFor(['h3'],$all)===null&&$vault->owner()===$host['id'],'with nothing waiting, nothing is taken and the vault works for the token\'s account again');
    // The video goes to the guest's library, never the host's.
    $video=(string)file_get_contents(__DIR__.'/fixtures/frames.mp4');
    $vault->useOwner($guest['id']);
    $up=$jobs->startVideoUpload($guestJob,strlen($video),50*1048576,$guestKey);$vault->appendUpload($up,0,$video,$guestKey);
    $done=$jobs->finishVideo($guestJob,$up,['width'=>64,'height'=>48,'duration'=>1.0,'fps'=>24,'frames'=>24,'audio'=>false],dataUrl(64,48),$guestKey);
    check($done['status']==='completed'&&count($done['image_ids'])===1,'the request made on the shared GPU is completed');
    $made=$vault->video($done['image_ids'][0],$guestKey);
    check($made['prompt']==='A chuva do Trabalho','its video is in the account\'s own library');
    $vault->useOwner($host['id']);
    refuses(fn()=>$vault->video($done['image_ids'][0],$hostKey),404,'and not in the host\'s');

    // The page: the account sees the host's notebook as its GPU while it says yes.
    $hostGpu=(new Gpu($vault))->forUser($host['id']);
    $hostGpu->heartbeat(['phase'=>'ready','gpu'=>'NVIDIA A100','vram'=>81920,'started'=>time(),'idle_since'=>time()]);
    $vault->useOwner($guest['id']);
    $status=(new Gpu($vault))->status();
    check($status['token']===null&&$status['worker']['gpu']==='NVIDIA A100'&&$status['worker']['host']==='Johan','an account without a notebook of its own sees the shared one, with whose it is');
    check($status['shared'][0]['state']==='on'&&$status['shares'][0]['name']!=='Trabalho','and the GPUs shared with it, and the accounts it could share its own with');
    $vault->useOwner($host['id']);
    check(!isset((new Gpu($vault))->status()['worker']['host']),'the host sees its own notebook');
    // The account manages that GPU as the host does (one person may run one Colab for several accounts): it turns it off
    // and chooses its idle minutes, which are the host's, from its own account.
    $vault->useOwner($guest['id']);
    $guestGpu=new Gpu($vault);
    $guestGpu->setIdleMinutes(60);$guestGpu->requestStop();
    $directives=$hostGpu->directives();
    check($directives['idle_minutes']===60&&$directives['stop']===true,'the account turns the shared GPU off and sets its idle minutes, the host\'s own');
    $status=$guestGpu->status();
    check($status['host']==='Johan'&&$status['idle_minutes']===60&&$status['worker']['stopping']===true,'and sees them as the host does');
    check((int)$vault->db->query("SELECT COUNT(*) FROM gpu_workers WHERE user_id='".$guest['id']."'")->fetchColumn()===0,'without a GPU of its own being made for it');
    $hostGpu->bye('asked');
    $status=$guestGpu->status();
    check($status['worker']===null&&$status['host']==='Johan'&&$status['idle_minutes']===60,'off, it is still the GPU the account manages and turns on');
    $guestToken=$guestGpu->issueToken($guest['id'],$guestKey);
    $status=$guestGpu->status();
    check($status['host']===null&&$status['idle_minutes']===15,'an account with a token of its own manages its own GPU while the shared one is off');
    $guestGpu->forUser($guest['id'])->heartbeat(['phase'=>'ready','started'=>time()]);$hostGpu->heartbeat(['phase'=>'ready','started'=>time(),'idle_since'=>time()]);
    check($guestGpu->status()['host']===null&&!isset($guestGpu->status()['worker']['host']),'and its own notebook first while both are on');
    $guestGpu->revokeToken($guest['id']);
    check($guestGpu->status()['worker']['host']==='Johan','without it, the shared one again');
    $vault->useOwner($host['id']);
    (new Gpu($vault))->setIdleMinutes(15);
    check((new Gpu($vault))->status()['host']===null&&$hostGpu->directives()['idle_minutes']===15,'the host keeps managing its own GPU');

    // An account that turned password recovery off says yes the same way.
    $shares->answer($closed['id'],$closedKey,$host['id'],true);
    check(isset($members()[$closed['id']]),'an account closed to administrators can still choose to use a shared GPU');

    // No: the sealed copy goes, and the worker stops serving it at once.
    $shares->answer($guest['id'],$guestKey,$host['id'],false);
    check(!isset($members()[$guest['id']])&&$vault->db->query("SELECT sealed FROM gpu_shares WHERE guest_id='".$guest['id']."'")->fetchColumn()===null,'saying no drops the sealed key at once');
    $vault->useOwner($guest['id']);
    check((new Gpu($vault))->status()['worker']===null&&!(new Gpu($vault))->hasToken(),'and the account no longer sees or uses that GPU');
    $shares->prepare($guest['id'],$guestKey);
    check(!isset($members()[$guest['id']]),'its next request seals nothing');
    $shares->answer($guest['id'],$guestKey,$host['id'],true);
    check(isset($members()[$guest['id']]),'yes again works again');

    // The host stops offering: the worker no longer serves it; offering again needs no new yes.
    $shares->offer($host['id'],$guest['id'],false);
    check(!isset($members()[$guest['id']])&&$shares->received($guest['id'])===[],'no longer offered, the account is not served and no longer sees the offer');
    refuses(fn()=>$shares->answer($guest['id'],$guestKey,$host['id'],true),404,'nor can it say yes to it');
    $shares->offer($host['id'],$guest['id'],true);
    check(isset($members()[$guest['id']]),'offered again, the earlier yes still holds');

    // A new token: every account seals its key again on its next request, so the old token opens none of them.
    $oldBox=$gpu->openToken($token)[2];
    $token=$gpu->issueToken($host['id'],$hostKey);
    check($gpu->openToken('igv_'.substr($token,4,24).'_'.str_repeat('A',43))===null,'a token with the wrong secret opens nothing');
    check($members()===[]&&$shares->members($host['id'],$oldBox)===[],'a new token: the copies made for the old one are not used');
    check(array_column($shares->offers($host['id']),'state','name')['Trabalho']==='waiting','the host sees the account waiting for its next request');
    $shares->prepare($guest['id'],$guestKey);
    check(array_keys($members())===[$guest['id']],'its next request seals it for the new token');

    // A token made before tokens had a key pair gets one the first time its notebook calls.
    $vault->db->exec('UPDATE gpu_workers SET box_public=NULL, box_secret=NULL');
    $shares->prepare($guest['id'],$guestKey);
    check(array_column($shares->received($guest['id']),'state','name')['Johan']==='waiting','an old token: the account waits for the notebook');
    [, , $box]=$gpu->openToken($token);
    check(is_string($box)&&$vault->db->query('SELECT box_public FROM gpu_workers')->fetchColumn()===sodium_crypto_box_publickey($box),'the notebook\'s first call makes the key pair');
    check($gpu->openToken($token)[2]===$box,'and later calls use the same one');
    $shares->prepare($guest['id'],$guestKey);
    check(isset($members()[$guest['id']]),'then the account\'s next request seals its key for it');

    // Revoking the token, a new account made with "Use my GPU too", and deleting accounts.
    $gpu->revokeToken($host['id']);
    check($gpu->openToken($token)===null&&$vault->db->query('SELECT box_public FROM gpu_workers')->fetchColumn()===null,'a revoked token has no key pair left');
    $token=$gpu->issueToken($host['id'],$hostKey);
    $newKey=random_bytes(32);$new=$users->create('Novo','novo-password-long-enough',$newKey);
    $shares->give($host['id'],$new['id'],$newKey);
    check(isset($members()[$new['id']])&&$members()[$new['id']]['key']===$newKey,'a new account made with Use my GPU too is served at once');
    $users->delete($new['id']);$users->delete($guest['id']);
    check((int)$vault->db->query('SELECT COUNT(*) FROM gpu_shares')->fetchColumn()===1&&array_keys($members())===[],'deleting an account removes what it shared or was shared');
    $users->delete($closed['id']);
    check((int)$vault->db->query('SELECT COUNT(*) FROM gpu_shares')->fetchColumn()===0,'and the last one too');

    echo "All $count GPU sharing checks passed.\n";
} finally {
    if (is_dir($dir)) { $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST); foreach($it as $f) $f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname()); rmdir($dir); }
}
