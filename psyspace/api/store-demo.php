<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
require_once __DIR__.'/_init.php';
require_once __DIR__.'/method-definitions.php';
require_once __DIR__.'/method-catalog.php';
function sd_json(array $d,int $s=200): never { http_response_code($s); echo json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function sd_token($v): string { $v=preg_replace('/[^a-f0-9]/','',(string)$v); return strlen($v)===64?$v:''; }
function sd_user(PDO $pdo): array {
 $p=explode(':',(string)($_COOKIE['STORE_REMEMBER']??''),2);
 if(count($p)!==2||!preg_match('/^[a-f0-9]{24}$/',$p[0])||!preg_match('/^[a-f0-9]{64}$/',$p[1]))sd_json(['ok'=>false,'error'=>'auth_required'],401);
 $q=$pdo->prepare('SELECT user_id,validator_hash,UNIX_TIMESTAMP(expires_at) expires FROM psyspace_store_remember_tokens WHERE selector=:s LIMIT 1');$q->execute(['s'=>$p[0]]);$r=$q->fetch(PDO::FETCH_ASSOC);
 if(!$r||(int)$r['expires']<time()||!hash_equals((string)$r['validator_hash'],hash('sha256',$p[1])))sd_json(['ok'=>false,'error'=>'auth_required'],401);
 $q=$pdo->prepare('SELECT id FROM psyspace_store_users WHERE id=:id AND is_active=1');$q->execute(['id'=>(int)$r['user_id']]);$id=(int)$q->fetchColumn();if(!$id)sd_json(['ok'=>false,'error'=>'auth_required'],401);return ['id'=>$id];
}
function sd_test(PDO $pdo,string $token,bool $lock=false): array {
 if($token==='')sd_json(['ok'=>false,'error'=>'invalid_token'],400);
 $q=$pdo->prepare("SELECT * FROM psyspace_store_demo_tests WHERE token_hash=:h LIMIT 1".($lock?' FOR UPDATE':''));$q->execute(['h'=>hash('sha256',$token)]);$t=$q->fetch(PDO::FETCH_ASSOC);
 if(!$t||(int)strtotime((string)$t['expires_at'])<=time())sd_json(['ok'=>false,'error'=>'test_unavailable'],404);return $t;
}
try{
 $pdo=psyspace_db();$method=$_SERVER['REQUEST_METHOD']??'GET';$action=(string)($_GET['action']??'');
 if($method==='GET'&&$action==='method'){
  $t=sd_test($pdo,sd_token($_GET['token']??''));if($t['status']!=='open'||empty($t['connected_at']))sd_json(['ok'=>false,'error'=>'test_not_connected'],403);
  $m=psyspace_method_definition($pdo,'class_climate');if(!$m)sd_json(['ok'=>false,'error'=>'method_unavailable'],404);unset($m['polarity']);
  sd_json(['ok'=>true,'method'=>$m,'test'=>['class_name'=>$t['class_name'],'student_name'=>$t['student_name'],'test_title'=>$t['test_title']]]);
 }
 if($method==='POST'){
  $in=psyspace_read_json();$action=(string)($in['action']??'');
  if($action==='connect'){
   $token=sd_token($in['token']??'');$pdo->beginTransaction();$t=sd_test($pdo,$token,true);
   if($t['status']!=='open'||(int)$t['connections_open']!==1){$pdo->rollBack();sd_json(['ok'=>false,'error'=>'Подключение уже закрыто.'],403);}
   if(!empty($t['connected_at'])){$pdo->rollBack();sd_json(['ok'=>false,'error'=>'К тестированию уже подключился участник.'],409);}
   $q=$pdo->prepare("UPDATE psyspace_store_demo_tests SET connected_at=NOW() WHERE id=:id AND connected_at IS NULL AND connections_open=1");$q->execute(['id'=>$t['id']]);$pdo->commit();sd_json(['ok'=>true]);
  }
  if($action==='submit'){
   $token=sd_token($in['token']??'');$answers=$in['answers']??null;if($token===''||!is_array($answers))sd_json(['ok'=>false,'error'=>'invalid_input'],400);
   $pdo->beginTransaction();$t=sd_test($pdo,$token,true);
   if($t['status']!=='open'||empty($t['connected_at'])){$pdo->rollBack();sd_json(['ok'=>false,'error'=>'test_unavailable'],403);}
   $def=psyspace_method_definition($pdo,'class_climate');$questions=$def['questions']??[];if(!$questions||count($answers)!==count($questions)){$pdo->rollBack();sd_json(['ok'=>false,'error'=>'Ответьте на все утверждения.'],400);}
   $clean=[];$sum=0;foreach($questions as $q){$id=(string)$q['id'];$v=$answers[$id]??null;if(!in_array((string)$v,['0','1','2','3'],true)){$pdo->rollBack();sd_json(['ok'=>false,'error'=>'Ответьте на все утверждения.'],400);}$clean[$id]=(int)$v;$sum+=(int)$v;}
   $score=round($sum/count($questions),3);$q=$pdo->prepare("UPDATE psyspace_store_demo_tests SET status='completed',answers_json=:a,score=:s,completed_at=NOW(),expires_at=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE id=:id AND status='open'");$q->execute(['a'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'s'=>$score,'id'=>$t['id']]);$pdo->commit();sd_json(['ok'=>true]);
  }
  if($action==='close'){
   $u=sd_user($pdo);$token=sd_token($in['token']??'');$q=$pdo->prepare("UPDATE psyspace_store_demo_tests SET connections_open=0 WHERE user_id=:u AND token_hash=:h AND status='open'");$q->execute(['u'=>$u['id'],'h'=>hash('sha256',$token)]);if(!$q->rowCount())sd_json(['ok'=>false,'error'=>'Не удалось закрыть подключение.'],404);sd_json(['ok'=>true]);
  }
  if($action==='create'){
   $u=sd_user($pdo);$class=trim((string)($in['class_name']??''));$student=trim((string)($in['student_name']??''));$title=trim((string)($in['test_title']??''));
   if($class===''||mb_strlen($class)>80||$student===''||mb_strlen($student)>160||$title===''||mb_strlen($title)>150)sd_json(['ok'=>false,'error'=>'Заполните все поля корректно.'],400);
   $token=bin2hex(random_bytes(32));$q=$pdo->prepare("INSERT INTO psyspace_store_demo_tests(user_id,token_hash,class_name,student_name,test_title,method_key,status,expires_at,connections_open) VALUES(:u,:h,:c,:n,:t,'class_climate','open',DATE_ADD(NOW(),INTERVAL 2 HOUR),1)");$q->execute(['u'=>$u['id'],'h'=>hash('sha256',$token),'c'=>$class,'n'=>$student,'t'=>$title]);sd_json(['ok'=>true,'token'=>$token,'url'=>'/psyspace/store/demo-test.php?token='.$token,'manage_url'=>'/psyspace/store/demo-test.php?manage=1&token='.$token],201);
  }
  sd_json(['ok'=>false,'error'=>'invalid_action'],400);
 }
 if($method==='GET'&&$action==='owner_status'){
  $u=sd_user($pdo);$token=sd_token($_GET['token']??'');$q=$pdo->prepare("SELECT class_name,student_name,test_title,status,connections_open,connected_at,completed_at,UNIX_TIMESTAMP(expires_at) expires_at FROM psyspace_store_demo_tests WHERE user_id=:u AND token_hash=:h LIMIT 1");$q->execute(['u'=>$u['id'],'h'=>hash('sha256',$token)]);$t=$q->fetch(PDO::FETCH_ASSOC);if(!$t)sd_json(['ok'=>false,'error'=>'test_unavailable'],404);sd_json(['ok'=>true,'connected'=>!empty($t['connected_at'])?1:0,'connections_open'=>(bool)$t['connections_open'],'status'=>$t['status'],'completed'=>!empty($t['completed_at']),'expires_at'=>(int)$t['expires_at'],'test'=>['class_name'=>$t['class_name'],'student_name'=>$t['student_name'],'test_title'=>$t['test_title']]]);
 }
 if($method==='GET'&&$action==='result'){
  $u=sd_user($pdo);$id=(int)($_GET['id']??0);$q=$pdo->prepare("SELECT id,class_name,student_name,test_title,status,score,answers_json,created_at,completed_at,UNIX_TIMESTAMP(expires_at) expires_at FROM psyspace_store_demo_tests WHERE id=:id AND user_id=:u LIMIT 1");$q->execute(['id'=>$id,'u'=>$u['id']]);$t=$q->fetch(PDO::FETCH_ASSOC);if(!$t)sd_json(['ok'=>false,'error'=>'Карточка не найдена.'],404);if($t['status']!=='completed')sd_json(['ok'=>false,'error'=>'Тестирование ещё не завершено.'],409);if((int)$t['expires_at']<=time()){ $pdo->prepare("DELETE FROM psyspace_store_demo_tests WHERE id=:id AND user_id=:u")->execute(['id'=>$id,'u'=>$u['id']]);sd_json(['ok'=>false,'error'=>'Срок хранения карточки истёк.'],410);}
  $def=psyspace_method_definition($pdo,'class_climate');$answers=$t['answers_json']?json_decode((string)$t['answers_json'],true):[];$questions=[];foreach(($def['questions']??[]) as $q){$qid=(string)$q['id'];$v=$answers[$qid]??null;$label=null;if($v!==null){$scale=$def['scale']??[];$label=$scale[(string)$v]??$scale[(int)$v]??(string)$v;} $questions[]=['id'=>$qid,'text'=>(string)($q['text']??''),'answer'=>$label,'value'=>$v===null?null:(int)$v];}
  sd_json(['ok'=>true,'test'=>['id'=>(int)$t['id'],'class_name'=>$t['class_name'],'student_name'=>$t['student_name'],'test_title'=>$t['test_title'],'score'=>(float)$t['score'],'created_at'=>$t['created_at'],'completed_at'=>$t['completed_at'],'expires_at'=>(int)$t['expires_at']],'questions'=>$questions,'method_title'=>$def['title']??'Социально-психологический климат']);
 }
 if($method==='GET'&&$action==='list'){
  $u=sd_user($pdo);$pdo->prepare("DELETE FROM psyspace_store_demo_tests WHERE user_id=:u AND expires_at<=NOW()")->execute(['u'=>$u['id']]);$q=$pdo->prepare("SELECT id,class_name,student_name,test_title,status,score,answers_json,created_at,completed_at,UNIX_TIMESTAMP(expires_at) expires_at FROM psyspace_store_demo_tests WHERE user_id=:u AND status='completed' ORDER BY id DESC LIMIT 20");$q->execute(['u'=>$u['id']]);$items=$q->fetchAll(PDO::FETCH_ASSOC);foreach($items as &$x){$x['answers']=$x['answers_json']?json_decode($x['answers_json'],true):null;unset($x['answers_json']);}unset($x);sd_json(['ok'=>true,'tests'=>$items]);
 }
 sd_json(['ok'=>false,'error'=>'invalid_action'],400);
}catch(Throwable $e){if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();error_log('[Store demo] '.$e->getMessage());sd_json(['ok'=>false,'error'=>'server_error'],500);}
