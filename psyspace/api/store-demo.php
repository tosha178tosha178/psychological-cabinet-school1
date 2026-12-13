<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
require_once __DIR__.'/_init.php';
require_once __DIR__.'/method-definitions.php';
require_once __DIR__.'/method-catalog.php';

function store_demo_json(array $data,int $status=200): never { http_response_code($status); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function store_demo_user(PDO $pdo): array {
 $parts=explode(':',(string)($_COOKIE['STORE_REMEMBER']??''),2);
 if(count($parts)!==2||!preg_match('/^[a-f0-9]{24}$/',$parts[0])||!preg_match('/^[a-f0-9]{64}$/',$parts[1])) store_demo_json(['ok'=>false,'error'=>'auth_required'],401);
 $q=$pdo->prepare('SELECT user_id,validator_hash,UNIX_TIMESTAMP(expires_at) AS expires FROM psyspace_store_remember_tokens WHERE selector=:s LIMIT 1');
 $q->execute(['s'=>$parts[0]]);$row=$q->fetch(PDO::FETCH_ASSOC);
 if(!$row||(int)$row['expires']<time()||!hash_equals((string)$row['validator_hash'],hash('sha256',$parts[1]))) store_demo_json(['ok'=>false,'error'=>'auth_required'],401);
 $q=$pdo->prepare('SELECT id FROM psyspace_store_users WHERE id=:id AND is_active=1');$q->execute(['id'=>(int)$row['user_id']]);$id=(int)$q->fetchColumn();
 if(!$id)store_demo_json(['ok'=>false,'error'=>'auth_required'],401);
 return ['id'=>$id];
}
try {
 $pdo=psyspace_db();$user=store_demo_user($pdo);$action=(string)($_GET['action']??'list');
 if(($_SERVER['REQUEST_METHOD']??'GET')==='GET') {
  if($action==='method') {
   $token=preg_replace('/[^a-f0-9]/','',(string)($_GET['token']??''));
   if(strlen($token)!==64)store_demo_json(['ok'=>false,'error'=>'invalid_token'],400);
   $q=$pdo->prepare('SELECT class_name,student_name,test_title,status,UNIX_TIMESTAMP(expires_at) AS expires_at FROM psyspace_store_demo_tests WHERE user_id=:uid AND token_hash=:hash LIMIT 1');
   $q->execute(['uid'=>$user['id'],'hash'=>hash('sha256',$token)]);$test=$q->fetch(PDO::FETCH_ASSOC);
   if(!$test||$test['status']!=='open'||(int)$test['expires_at']<=time())store_demo_json(['ok'=>false,'error'=>'test_unavailable'],404);
   $method=psyspace_method_definition($pdo,'class_climate');
   if(!$method)store_demo_json(['ok'=>false,'error'=>'method_unavailable'],404);
   unset($method['polarity']);
   store_demo_json(['ok'=>true,'method'=>$method,'test'=>$test]);
  }
  if($action!=='list')store_demo_json(['ok'=>false,'error'=>'invalid_action'],400);
  $pdo->prepare("DELETE FROM psyspace_store_demo_tests WHERE user_id=:uid AND expires_at<=NOW()")->execute(['uid'=>$user['id']]);
  $q=$pdo->prepare("SELECT id,class_name,student_name,test_title,status,score,answers_json,created_at,completed_at,UNIX_TIMESTAMP(expires_at) AS expires_at FROM psyspace_store_demo_tests WHERE user_id=:uid ORDER BY id DESC LIMIT 20");
  $q->execute(['uid'=>$user['id']]);$tests=$q->fetchAll(PDO::FETCH_ASSOC);foreach($tests as &$item){$item['answers']=$item['answers_json']?json_decode((string)$item['answers_json'],true):null;unset($item['answers_json']);}unset($item);store_demo_json(['ok'=>true,'tests'=>$tests]);
 }
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')store_demo_json(['ok'=>false,'error'=>'method_not_allowed'],405);
 psyspace_check_same_origin();$in=psyspace_read_json();$action=(string)($in['action']??'');
 if($action==='create') {
  $class=trim((string)($in['class_name']??''));$student=trim((string)($in['student_name']??''));$title=trim((string)($in['test_title']??''));
  if($class===''||mb_strlen($class,'UTF-8')>80||$student===''||mb_strlen($student,'UTF-8')>160||$title===''||mb_strlen($title,'UTF-8')>150)store_demo_json(['ok'=>false,'error'=>'Заполните все поля корректно.'],400);
  $token=bin2hex(random_bytes(32));
  $q=$pdo->prepare("INSERT INTO psyspace_store_demo_tests(user_id,token_hash,class_name,student_name,test_title,method_key,status,expires_at) VALUES(:uid,:hash,:class,:student,:title,'class_climate','open',DATE_ADD(NOW(),INTERVAL 2 HOUR))");
  $q->execute(['uid'=>$user['id'],'hash'=>hash('sha256',$token),'class'=>$class,'student'=>$student,'title'=>$title]);
  store_demo_json(['ok'=>true,'url'=>'/psyspace/store/demo-test.php?token='.$token],201);
 }
 if($action==='submit') {
  $token=preg_replace('/[^a-f0-9]/','',(string)($in['token']??''));$answers=$in['answers']??null;
  if(strlen($token)!==64||!is_array($answers))store_demo_json(['ok'=>false,'error'=>'invalid_input'],400);
  $pdo->beginTransaction();
  $q=$pdo->prepare("SELECT * FROM psyspace_store_demo_tests WHERE user_id=:uid AND token_hash=:hash AND status='open' AND expires_at>NOW() LIMIT 1 FOR UPDATE");
  $q->execute(['uid'=>$user['id'],'hash'=>hash('sha256',$token)]);$test=$q->fetch(PDO::FETCH_ASSOC);
  if(!$test){$pdo->rollBack();store_demo_json(['ok'=>false,'error'=>'test_unavailable'],404);}
  $definition=psyspace_method_definition($pdo,'class_climate');$questions=$definition['questions']??[];
  if(count($answers)!==count($questions)){$pdo->rollBack();store_demo_json(['ok'=>false,'error'=>'Ответьте на все утверждения.'],400);}
  $clean=[];$sum=0;
  foreach($questions as $question){$id=(string)$question['id'];$value=$answers[$id]??null;if(!in_array((string)$value,['0','1','2','3'],true)){$pdo->rollBack();store_demo_json(['ok'=>false,'error'=>'Ответьте на все утверждения.'],400);}$clean[$id]=(int)$value;$sum+=(int)$value;}
  $score=round($sum/count($questions),3);
  $q=$pdo->prepare("UPDATE psyspace_store_demo_tests SET status='completed',answers_json=:answers,score=:score,completed_at=NOW(),expires_at=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE id=:id AND status='open'");
  $q->execute(['answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'score'=>$score,'id'=>(int)$test['id']]);
  $pdo->commit();store_demo_json(['ok'=>true,'redirect'=>'/psyspace/store/']);
 }
 store_demo_json(['ok'=>false,'error'=>'invalid_action'],400);
} catch(Throwable $e) { if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();error_log('[Store demo] '.$e->getMessage());store_demo_json(['ok'=>false,'error'=>'server_error'],500); }
