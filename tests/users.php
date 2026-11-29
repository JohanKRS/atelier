<?php
declare(strict_types=1);
// Editing users: the administrator role passes from one user to another with nothing of either library lost, there is
// always an administrator, and an administrator gives a new password to an account that allows recovery, which then
// opens with the same library key. No real API calls. Run: php tests/users.php
require dirname(__DIR__).'/app/bootstrap.php';
Studio\I18n::use('pt-BR'); // the tests read the Portuguese interface (assets/i18n/pt-BR.json)
use Studio\{Vault,Users,Stories,HttpError};

$count=0;
function check(bool $condition,string $message): void { global $count; if(!$condition)throw new RuntimeException($message);$count++;echo "PASS $message\n"; }
function refuses(callable $fn,int $status,string $message): void
{ try{$fn();}catch(HttpError $e){check($e->status===$status,$message);return;} throw new RuntimeException($message); }

$dir=sys_get_temp_dir().'/imagegen-users-'.bin2hex(random_bytes(6));
try{
    $vault=new Vault($dir);$users=new Users($vault);
    // The owner of the installation (the first administrator) with a picture, a story and a key of their own.
    $johanKey=random_bytes(32);$johan=$users->create('Johan','johan-password-long-enough',$johanKey,true);
    $johan=$users->prepare($johan,$johanKey);
    check($johan['box_public']!==null&&$johan['recovery_key']!==null&&$johan['escrow']!==null&&$vault->get('recovery_public')!==null,'the first administrator makes the recovery key on their first request and holds it');
    check($users->summary($johan)['recovery']==='ready'&&$users->canRecover($johan,$johanKey),'and their own account is ready for recovery');
    check($users->prepare($johan,$johanKey)===$johan,'once all is in place a request changes nothing');
    $vault->useOwner($johan['id']);
    $vault->setApiKey('sk-test-placeholder-for-unit-tests',$johanKey);
    $im=imagecreatetruecolor(8,8);ob_start();imagepng($im);$png=(string)ob_get_clean();imagedestroy($im);
    $picture=$vault->saveImage($png,['prompt'=>'um retrato','operation'=>'generate','options'=>[]],$johanKey);
    $stories=new Stories($vault);$story=$stories->create('Uma história',$johanKey);
    check($vault->readerAbout($johanKey)===Vault::ABOUT_START,'the first user starts with the example of what to write about themselves as a reader');
    $token=$users->issueToken($johan['id'],$johanKey);

    // A user made before this version: no key pair and no sealed copy until their next request.
    $workKey=random_bytes(32);$work=$users->create('Trabalho','work-password-long-enough',$workKey);
    $vault->db->prepare('UPDATE users SET box_public=NULL,box_secret=NULL,escrow=NULL WHERE id=?')->execute([$work['id']]);
    $work=$users->find($work['id']);
    check($users->summary($work)['recovery']==='pending','an account from before is ready for recovery only after its next request');
    refuses(fn()=>$users->resetPassword($johan,$johanKey,$work['id'],'new-work-password-long'),409,'until then its password cannot be changed by the administrator');
    $work=$users->prepare($work,$workKey);
    check($users->summary($work)['recovery']==='ready'&&$work['recovery_key']===null,'after it, it is, and an account that is not an administrator never holds the recovery secret');

    // A new general administrator, made by the current one.
    $geralKey=random_bytes(32);$geral=$users->create('Geral','geral-password-long-enough',$geralKey,true);
    check($geral['admin']&&$geral['escrow']!==null&&$users->summary($geral)['recovery']==='ready','a new administrator is ready for recovery as it is made');
    check(!$users->canRecover($geral,$geralKey),'it gets the recovery secret only from an administrator who holds it');
    $users->prepare($users->find($johan['id']),$johanKey);
    check($users->canRecover($users->find($geral['id']),$geralKey),'the next request of the administrator who holds it hands it over');

    // Signed in as Geral: Johan stops being an administrator, with nothing of his lost.
    $before=$vault->get('recovery_public');
    $users->setAdmin($users->find($geral['id']),$geralKey,$johan['id'],false);
    $johan=$users->find($johan['id']);
    check(!$johan['admin']&&$johan['recovery_key']===null,'an administrator takes the role away from another, who loses the recovery secret');
    check($vault->get('recovery_public')!==$before&&$users->canRecover($users->find($geral['id']),$geralKey),'the recovery key changes, and the remaining administrator holds the new one');
    check($users->summary($johan)['recovery']==='ready'&&$users->summary($users->find($work['id']))['recovery']==='ready','the sealed copies of every account are made again for the new recovery key');
    check($users->unwrap($johan,'johan-password-long-enough')===$johanKey,'the former administrator still signs in with the same password and key');
    $vault->useOwner($johan['id']);
    check($vault->apiKey($johanKey)==='sk-test-placeholder-for-unit-tests'&&$vault->image($picture['id'],$johanKey)['id']===$picture['id']&&$stories->get($story['id'],$johanKey)['title']==='Uma história','their API key, pictures and stories are all there');
    check($vault->readerAbout($johanKey)===Vault::ABOUT_START,'and what they wrote about themselves as a reader (the example of the first user) stays, not going with the role');
    [$tokenUser,$tokenKey]=$users->resolveToken($token);
    check($tokenUser['id']===$johan['id']&&$tokenKey===$johanKey,'their MCP token still works');
    $vault->useOwner($geral['id']);
    check($vault->readerAbout($geralKey)==='','the new administrator does not take the example');

    // There is always an administrator.
    refuses(fn()=>$users->setAdmin($users->find($geral['id']),$geralKey,$geral['id'],false),409,'the last administrator cannot stop being one');
    refuses(fn()=>$users->delete($geral['id']),409,'nor be deleted');
    check($users->adminCount()===1,'one administrator remains');

    // A new password for another account, which then opens with the same key; the other sessions end.
    $epoch=$users->find($johan['id'])['epoch'];
    $users->resetPassword($users->find($geral['id']),$geralKey,$johan['id'],'johan-new-password-long');
    $johan=$users->find($johan['id']);
    check($users->unwrap($johan,'johan-new-password-long')===$johanKey&&$johan['epoch']!==$epoch,'an administrator gives another account a new password: the same library key opens, and its sessions end');
    refuses(fn()=>$users->unwrap($johan,'johan-password-long-enough'),401,'the old password stops working');
    check($users->resolveToken($token)!==null,'the MCP token keeps working after the new password');
    refuses(fn()=>$users->resetPassword($johan,$johanKey,$work['id'],'another-password-long'),409,'someone who is not an administrator holds no recovery secret');
    refuses(fn()=>$users->resetPassword($users->find($geral['id']),$geralKey,$geral['id'],'another-password-long'),409,'an administrator changes their own password in Name and password');
    refuses(fn()=>$users->resetPassword($users->find($geral['id']),$geralKey,$work['id'],'short'),422,'the new password needs 12 characters');

    // An account that turns recovery off stays closed even to the administrator.
    $work=$users->setRecoverable($users->find($work['id']),$workKey,false);
    check($work['escrow']===null&&$users->summary($work)['recovery']==='off','an account turns recovery off and its sealed copy is erased');
    refuses(fn()=>$users->resetPassword($users->find($geral['id']),$geralKey,$work['id'],'another-password-long'),409,'and then the administrator cannot give it a new password');
    check($users->prepare($work,$workKey)['escrow']===null,'nor does a later request make the copy again');
    $work=$users->setRecoverable($work,$workKey,true);
    check($users->summary($work)['recovery']==='ready','turning it back on makes it ready again');

    // Giving the role back: the new administrator gets the recovery secret at once.
    $users->setAdmin($users->find($geral['id']),$geralKey,$johan['id'],true);
    check($users->canRecover($users->find($johan['id']),$johanKey),'an administrator gives the role to another, who gets the recovery secret at once');
    $users->setAdmin($users->find($johan['id']),$johanKey,$johan['id'],false);
    check(!$users->find($johan['id'])['admin']&&$users->canRecover($users->find($geral['id']),$geralKey),'an administrator can give up the role while another remains');

    // When nobody holds the recovery secret any more, the next administrator to make a request makes a new one.
    $vault->db->exec('UPDATE users SET recovery_key=NULL');
    $geral=$users->prepare($users->find($geral['id']),$geralKey);
    check($users->canRecover($geral,$geralKey)&&$users->summary($geral)['recovery']==='ready','a lost recovery key is made again by the next administrator');
    check($users->summary($users->find($work['id']))['recovery']==='pending','and the other accounts are ready again after their next request');
    $users->prepare($users->find($work['id']),$workKey);$users->prepare($users->find($johan['id']),$johanKey);
    check($users->summary($users->find($work['id']))['recovery']==='ready'&&$users->summary($users->find($johan['id']))['recovery']==='ready','as they make one');

    // Deleting an administrator who held the secret changes it.
    $users->setAdmin($geral,$geralKey,$work['id'],true);
    $before=$vault->get('recovery_public');
    $users->delete($work['id'],$users->find($geral['id']),$geralKey);
    check($users->find($work['id'])===null&&$vault->get('recovery_public')!==$before&&$users->canRecover($users->find($geral['id']),$geralKey),'deleting an administrator changes the recovery key, which the others keep');
    check($users->summary($users->find($johan['id']))['recovery']==='ready','and the other accounts stay ready');

    // Nothing of a library key or a secret is kept in the clear.
    $raw=implode('',array_map(fn($r)=>implode('',array_map('strval',$r)),$vault->db->query('SELECT * FROM users')->fetchAll()));
    check(!str_contains($raw,$johanKey)&&!str_contains($raw,$geralKey),'no library key is kept in the clear');
}finally{
    if(is_dir($dir)){ $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST); foreach($it as $f)$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname()); rmdir($dir); }
}
echo "$count checks passed\n";
