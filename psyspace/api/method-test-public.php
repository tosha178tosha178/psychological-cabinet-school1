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
 $q=$pdo->prepare("SELECT m.id,m.class_id,m.method_key,m.title,m.status,m.expires_at,m.connections_open,c.name AS class_name FROM method_test_sessions m INNER JOIN classes c ON c.id=m.class_id AND c.is_active=1 WHERE m.public_token=:token LIMIT 1");
 $q->execute(['token'=>$token]);$s=$q->fetch();
 if(!$s||$s['status']!=='open'||strtotime((string)$s['expires_at'])<time())return null;return $s;
}
function method_public_connection(PDO $pdo,int $sessionId,string $token,bool $lock=false): ?array {
 if(!preg_match('/^[a-f0-9]{64}$/',$token))return null;
 $sql='SELECT id,student_id,pin_attempts,blocked_until FROM method_test_connections WHERE session_id=:sid AND connection_token_hash=:hash LIMIT 1'.($lock?' FOR UPDATE':'');
 $q=$pdo->prepare($sql);$q->execute(['sid'=>$sessionId,'hash'=>hash('sha256',$token)]);return $q->fetch()?:null;
}
function method_public_progress(PDO $pdo,int $sessionId,int $studentId): array {
 $q=$pdo->prepare('SELECT current_question_index,answers_json FROM method_test_progress WHERE session_id=:sid AND student_id=:student LIMIT 1');
 $q->execute(['sid'=>$sessionId,'student'=>$studentId]);$row=$q->fetch();
 if(!$row)return ['current_question_index'=>0,'answers'=>[]];
 $answers=json_decode((string)$row['answers_json'],true);if(!is_array($answers))$answers=[];
 return ['current_question_index'=>(int)$row['current_question_index'],'answers'=>$answers];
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
   $known=method_public_connection($pdo,$sid,$connectionToken);
   if($known){
    $pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$known['id']]);
    $result=['ok'=>true,'connection_token'=>$connectionToken,'identified'=>!empty($known['student_id']),'connections_open'=>(bool)$s['connections_open']];
    if(!empty($known['student_id'])){
     $studentId=(int)$known['student_id'];
     $done=$pdo->prepare('SELECT 1 FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$done->execute(['sid'=>$sid,'student'=>$studentId]);
     if($done->fetchColumn())$result['completed']=true;
     else{
      $student=$pdo->prepare('SELECT display_name FROM students WHERE id=:id AND is_active=1');$student->execute(['id'=>$studentId]);
      $result['student_name']=(string)($student->fetchColumn()?:'');
      $result['progress']=method_public_progress($pdo,$sid,$studentId);
     }
    }
    psyspace_json($result);
   }
  }
  if(!(bool)$s['connections_open'])psyspace_json(['ok'=>false,'error'=>'connections_closed'],409);
  $connectionToken=bin2hex(random_bytes(32));
  $q=$pdo->prepare('INSERT INTO method_test_connections(session_id,connection_token_hash) VALUES(:sid,:hash)');
  $q->execute(['sid'=>$sid,'hash'=>hash('sha256',$connectionToken)]);
  psyspace_json(['ok'=>true,'connection_token'=>$connectionToken,'identified'=>false],201);
 }
 if($action==='heartbeat'){
  $connection=method_public_connection($pdo,$sid,$connectionToken);
  if(!$connection)psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);
  $pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
  psyspace_json(['ok'=>true]);
 }
 if(!in_array($action,['verify','save_progress','submit'],true))psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
 $secret=method_public_secret();
 if($action==='verify'){
  $pin=trim((string)($in['pin']??''));if(!preg_match('/^\d{8}$/',$pin))psyspace_json(['ok'=>false,'error'=>'invalid_pin'],400);
  $connection=method_public_connection($pdo,$sid,$connectionToken,true);if(!$connection)psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);
  if(!empty($connection['blocked_until'])&&strtotime((string)$connection['blocked_until'])>time())psyspace_json(['ok'=>false,'error'=>'pin_blocked'],429);
  $ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown').'|'.substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,180));
  $limit=$pdo->prepare('SELECT attempts,blocked_until FROM method_test_attempt_limits WHERE session_id=:sid AND ip_hash=:ip');$limit->execute(['sid'=>$sid,'ip'=>$ipHash]);$limitRow=$limit->fetch();
  if($limitRow&&$limitRow['blocked_until']&&strtotime((string)$limitRow['blocked_until'])>time())psyspace_json(['ok'=>false,'error'=>'pin_blocked'],429);
  $q=$pdo->prepare('SELECT id,student_id,pin_hash,blocked_until,used_at FROM method_test_pins WHERE session_id=:sid');$q->execute(['sid'=>$sid]);$match=null;
  foreach($q->fetchAll() as $p){$expected=hash_hmac('sha256',$sid.':'.(int)$p['student_id'].':'.$pin,$secret);if(hash_equals((string)$p['pin_hash'],$expected)){$match=$p;break;}}
  if(!$match){
   $up=$pdo->prepare('INSERT INTO method_test_attempt_limits(session_id,ip_hash,attempts,blocked_until) VALUES(:sid,:ip,1,NULL) ON DUPLICATE KEY UPDATE attempts=attempts+1,blocked_until=IF(attempts>=20,DATE_ADD(NOW(),INTERVAL 10 MINUTE),blocked_until)');
   $up->execute(['sid'=>$sid,'ip'=>$ipHash]);psyspace_json(['ok'=>false,'error'=>'invalid_pin'],401);
  }
  $pdo->prepare('UPDATE method_test_attempt_limits SET attempts=0,blocked_until=NULL WHERE session_id=:sid AND ip_hash=:ip')->execute(['sid'=>$sid,'ip'=>$ipHash]);
  if($match['blocked_until']&&strtotime((string)$match['blocked_until'])>time())psyspace_json(['ok'=>false,'error'=>'pin_blocked'],429);
  if($match['used_at'])psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);
  $studentQuery=$pdo->prepare('SELECT s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.id=:id AND s.is_active=1 AND h.class_id=:cid');$studentQuery->execute(['id'=>(int)$match['student_id'],'cid'=>(int)$s['class_id']]);$student=$studentQuery->fetchColumn();
  if(!$student)psyspace_json(['ok'=>false,'error'=>'student_unavailable'],404);
  $pdo->beginTransaction();
  $pinLock=$pdo->prepare('SELECT used_at FROM method_test_pins WHERE id=:id FOR UPDATE');$pinLock->execute(['id'=>(int)$match['id']]);
  if($pinLock->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
  if(!empty($connection['student_id'])&&(int)$connection['student_id']!==(int)$match['student_id']){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'connection_already_bound'],409);}
  $pdo->prepare('DELETE FROM method_test_connections WHERE session_id=:sid AND student_id=:student AND id<>:id')->execute(['sid'=>$sid,'student'=>(int)$match['student_id'],'id'=>(int)$connection['id']]);
  $pdo->prepare('UPDATE method_test_connections SET student_id=:student,pin_attempts=0,blocked_until=NULL,last_seen_at=NOW() WHERE id=:id')->execute(['student'=>(int)$match['student_id'],'id'=>(int)$connection['id']]);
  $pdo->commit();
  psyspace_json(['ok'=>true,'student_name'=>(string)$student,'progress'=>method_public_progress($pdo,$sid,(int)$match['student_id'])]);
 }
 $connection=method_public_connection($pdo,$sid,$connectionToken);
 if(!$connection||empty($connection['student_id']))psyspace_json(['ok'=>false,'error'=>'pin_required'],403);
 $studentId=(int)$connection['student_id'];$definition=psyspace_method_definitions()[$s['method_key']]??null;
 if(!$definition)psyspace_json(['ok'=>false,'error'=>'method_unavailable'],404);
 $questionIds=array_map(static fn($q)=>(string)$q['id'],$definition['questions']);
 if($action==='save_progress'){
  $done=$pdo->prepare('SELECT used_at FROM method_test_pins WHERE session_id=:sid AND student_id=:student');$done->execute(['sid'=>$sid,'student'=>$studentId]);$used=$done->fetchColumn();
  $responseCheck=$pdo->prepare('SELECT 1 FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$responseCheck->execute(['sid'=>$sid,'student'=>$studentId]);
  if($used!==null&&$used!==false||$responseCheck->fetchColumn())psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);
  $step=filter_var($in['current_question_index']??null,FILTER_VALIDATE_INT);$answers=$in['answers']??null;
  if($step===false||$step<0||$step>=count($questionIds)||!is_array($answers))psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
  $allowed=array_fill_keys($questionIds,true);$clean=[];
  foreach($answers as $questionId=>$value){$questionId=(string)$questionId;$number=filter_var($value,FILTER_VALIDATE_INT);if(!isset($allowed[$questionId])||$number===false||$number<0||$number>3)psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);$clean[$questionId]=$number;}
  $pdo->prepare('INSERT INTO method_test_progress(session_id,student_id,current_question_index,answers_json) VALUES(:sid,:student,:step,:answers) ON DUPLICATE KEY UPDATE current_question_index=VALUES(current_question_index),answers_json=VALUES(answers_json),updated_at=CURRENT_TIMESTAMP')
   ->execute(['sid'=>$sid,'student'=>$studentId,'step'=>$step,'answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
  $pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
  psyspace_json(['ok'=>true,'saved'=>true]);
 }
 $answers=$in['answers']??null;if(!is_array($answers)||count($answers)!==count($questionIds))psyspace_json(['ok'=>false,'error'=>'invalid_answers'],400);
 $clean=[];$sum=0;
 foreach($questionIds as $questionId){$value=filter_var($answers[$questionId]??null,FILTER_VALIDATE_INT);if($value===false||$value<0||$value>3)psyspace_json(['ok'=>false,'error'=>'invalid_answers'],400);$clean[$questionId]=$value;$sum+=$value;}
 $pdo->beginTransaction();
 $pinLock=$pdo->prepare('SELECT id,used_at FROM method_test_pins WHERE session_id=:sid AND student_id=:student FOR UPDATE');$pinLock->execute(['sid'=>$sid,'student'=>$studentId]);$pinRow=$pinLock->fetch();
 if(!$pinRow||$pinRow['used_at']){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
 $existing=$pdo->prepare('SELECT id FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$existing->execute(['sid'=>$sid,'student'=>$studentId]);
 if($existing->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
 $score=round($sum/count($clean),3);
 $insert=$pdo->prepare('INSERT INTO method_test_responses(session_id,student_id,answers_json,score) VALUES(:sid,:student,:answers,:score)');
 $insert->execute(['sid'=>$sid,'student'=>$studentId,'answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'score'=>$score]);
 $pdo->prepare('UPDATE method_test_pins SET used_at=NOW() WHERE id=:id')->execute(['id'=>(int)$pinRow['id']]);
 $pdo->prepare('DELETE FROM method_test_progress WHERE session_id=:sid AND student_id=:student')->execute(['sid'=>$sid,'student'=>$studentId]);
 $pdo->commit();psyspace_json(['ok'=>true,'message'=>'Ответы сохранены']);
}catch(Throwable $e){if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();error_log('[PsySpace] Method test public failure: '.$e->getMessage());psyspace_json(['ok'=>false,'error'=>'server_error'],500);}
