<?php
declare(strict_types=1);
require_once __DIR__.'/_init.php';
require_once __DIR__.'/method-definitions.php';
function method_public_secret(): string {
 $path=__DIR__.'/config.php';if(!is_file($path)||!is_readable($path))throw new RuntimeException('Configuration unavailable');
 $cfg=require $path;$secret=is_array($cfg)?(string)($cfg['setup_key']??''):'';
 if(strlen($secret)<32||str_contains($secret,'ВПИШИТЕ_'))throw new RuntimeException('Secret unavailable');return $secret;
}
function method_public_session(PDO $pdo,string $token): ?array {
 if(!preg_match('/^[a-f0-9]{64}$/',$token))return null;
 $q=$pdo->prepare("SELECT m.id,m.class_id,m.method_key,m.title,m.status,m.expires_at,m.connections_open,c.name AS class_name FROM method_test_sessions m INNER JOIN classes c ON c.id=m.class_id AND c.is_active=1 WHERE m.public_token=:token LIMIT 1");$q->execute(['token'=>$token]);$s=$q->fetch();
 if(!$s||$s['status']!=='open'||strtotime((string)$s['expires_at'])<time())return null;return $s;
}
try{
 $pdo=psyspace_db();$http=$_SERVER['REQUEST_METHOD']??'GET';
 if($http==='GET'){
  $s=method_public_session($pdo,trim((string)($_GET['token']??'')));if(!$s)psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404);
  $def=psyspace_method_definitions()[$s['method_key']]??null;if(!$def)psyspace_json(['ok'=>false,'error'=>'method_unavailable'],404);
  unset($def['polarity']);psyspace_json(['ok'=>true,'session'=>['title'=>$s['title'],'class_name'=>$s['class_name']],'method'=>$def]);
 }
 if($http!=='POST'){header('Allow: GET, POST');psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);}
 psyspace_check_same_origin();$in=psyspace_read_json();$s=method_public_session($pdo,trim((string)($in['token']??'')));if(!$s)psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404);
 $sid=(int)$s['id'];$action=(string)($in['action']??'');$connectionToken=trim((string)($in['connection_token']??''));
 if($action==='connect'){
  if($connectionToken!==''&&preg_match('/^[a-f0-9]{64}$/',$connectionToken)){
   $q=$pdo->prepare('SELECT id FROM method_test_connections WHERE session_id=:sid AND connection_token_hash=:hash LIMIT 1');$q->execute(['sid'=>$sid,'hash'=>hash('sha256',$connectionToken)]);$existing=$q->fetchColumn();
   if($existing){$pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$existing]);psyspace_json(['ok'=>true,'connection_token'=>$connectionToken,'connections_open'=>(bool)$s['connections_open']]);}
  }
  if(!(bool)$s['connections_open'])psyspace_json(['ok'=>false,'error'=>'connections_closed'],409);
  $connectionToken=bin2hex(random_bytes(32));$q=$pdo->prepare('INSERT INTO method_test_connections(session_id,connection_token_hash) VALUES(:sid,:hash)');$q->execute(['sid'=>$sid,'hash'=>hash('sha256',$connectionToken)]);
  psyspace_json(['ok'=>true,'connection_token'=>$connectionToken,'connections_open'=>true],201);
 }
 if($action==='heartbeat'){
  if(!preg_match('/^[a-f0-9]{64}$/',$connectionToken))psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);
  $q=$pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE session_id=:sid AND connection_token_hash=:hash');$q->execute(['sid'=>$sid,'hash'=>hash('sha256',$connectionToken)]);
  if(!$q->rowCount())psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);
  psyspace_json(['ok'=>true]);
 }
 $pin=trim((string)($in['pin']??''));if(!preg_match('/^\\d{8}$/',$pin))psyspace_json(['ok'=>false,'error'=>'invalid_pin'],400);$pin=trim((string)($in['pin']??''));if(!preg_match('/^\d{8}$/',$pin))psyspace_json(['ok'=>false,'error'=>'invalid_pin'],400);
 $ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown').'|'.substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,180));
 $limit=$pdo->prepare('SELECT attempts,blocked_until FROM method_test_attempt_limits WHERE session_id=:sid AND ip_hash=:ip');$limit->execute(['sid'=>$sid,'ip'=>$ipHash]);$limitRow=$limit->fetch();
 if($limitRow&&$limitRow['blocked_until']&&strtotime((string)$limitRow['blocked_until'])>time())psyspace_json(['ok'=>false,'error'=>'pin_blocked'],429);
 $secret=method_public_secret();$q=$pdo->prepare('SELECT id,student_id,pin_hash,attempts,blocked_until,used_at FROM method_test_pins WHERE session_id=:sid');$q->execute(['sid'=>$sid]);$pins=$q->fetchAll();$match=null;
 foreach($pins as $p){$expected=hash_hmac('sha256',$sid.':'.(int)$p['student_id'].':'.$pin,$secret);if(hash_equals((string)$p['pin_hash'],$expected)){$match=$p;break;}}
 if(!$match){
  $up=$pdo->prepare('INSERT INTO method_test_attempt_limits(session_id,ip_hash,attempts,blocked_until) VALUES(:sid,:ip,1,NULL) ON DUPLICATE KEY UPDATE attempts=attempts+1,blocked_until=IF(attempts>=20,DATE_ADD(NOW(),INTERVAL 10 MINUTE),blocked_until)');
  $up->execute(['sid'=>$sid,'ip'=>$ipHash]);psyspace_json(['ok'=>false,'error'=>'invalid_pin'],401);
 }
 $pdo->prepare('UPDATE method_test_attempt_limits SET attempts=0,blocked_until=NULL WHERE session_id=:sid AND ip_hash=:ip')->execute(['sid'=>$sid,'ip'=>$ipHash]);
 if($match['blocked_until']&&strtotime((string)$match['blocked_until'])>time())psyspace_json(['ok'=>false,'error'=>'pin_blocked'],429);
 if($match['used_at'])psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);
 $q=$pdo->prepare('SELECT s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.id=:id AND s.is_active=1 AND h.class_id=:cid LIMIT 1');$q->execute(['id'=>(int)$match['student_id'],'cid'=>(int)$s['class_id']]);$student=$q->fetchColumn();if(!$student)psyspace_json(['ok'=>false,'error'=>'student_unavailable'],404);
 if(($in['action']??'')==='verify'){
  psyspace_json(['ok'=>true,'student_name'=>$student]);
 }
 if(($in['action']??'')!=='submit')psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
 $def=psyspace_method_definitions()[$s['method_key']]??null;$answers=$in['answers']??null;
 if(!$def||!is_array($answers)||count($answers)!==count($def['questions']))psyspace_json(['ok'=>false,'error'=>'invalid_answers'],400);
 $sum=0;$clean=[];
 foreach($def['questions'] as $question){$id=$question['id'];$v=filter_var($answers[$id]??null,FILTER_VALIDATE_INT);if($v===false||$v<0||$v>3)psyspace_json(['ok'=>false,'error'=>'invalid_answers'],400);$clean[$id]=$v;$sum+=$v;}
 $score=round($sum/count($clean),3);$pdo->beginTransaction();
 $lock=$pdo->prepare('SELECT used_at FROM method_test_pins WHERE id=:id FOR UPDATE');$lock->execute(['id'=>(int)$match['id']]);if($lock->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
 $insert=$pdo->prepare('INSERT INTO method_test_responses(session_id,student_id,answers_json,score) VALUES(:sid,:student,:answers,:score)');
 $insert->execute(['sid'=>$sid,'student'=>(int)$match['student_id'],'answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'score'=>$score]);
 $pdo->prepare('UPDATE method_test_pins SET used_at=NOW() WHERE id=:id')->execute(['id'=>(int)$match['id']]);$pdo->commit();
 psyspace_json(['ok'=>true,'message'=>'Ответы сохранены']);
}catch(Throwable $e){if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();error_log('[PsySpace] Method test public failure: '.$e->getMessage());psyspace_json(['ok'=>false,'error'=>'server_error'],500);}
