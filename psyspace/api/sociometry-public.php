<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';

function sociometry_public_secret(): string {
 $configPath=__DIR__.'/config.php';
 if(!is_file($configPath)||!is_readable($configPath)) throw new RuntimeException('PsySpace configuration is unavailable.');
 $config=require $configPath;$secret=is_array($config)?(string)($config['setup_key']??''):'';
 if(strlen($secret)<32||str_contains($secret,'ВПИШИТЕ_'))throw new RuntimeException('PIN secret is unavailable.');
 return $secret;
}
function sociometry_session(PDO $pdo,string $token): ?array {
 if(!preg_match('/^[a-f0-9]{64}$/',$token))return null;
 $stmt=$pdo->prepare('SELECT d.id,d.class_id,d.title,d.status,d.expires_at,d.connections_open,c.name AS class_name FROM sociometry_sessions d INNER JOIN classes c ON c.id=d.class_id AND c.is_active=1 WHERE d.public_token=:token LIMIT 1');
 $stmt->execute(['token'=>$token]);$row=$stmt->fetch();
 if(!$row||$row['status']!=='open'||strtotime((string)$row['expires_at'])<time())return null;
 return $row;
}
function sociometry_connection(PDO $pdo,int $sessionId,string $rawToken,bool $lock=false): ?array {
 if(!preg_match('/^[a-f0-9]{64}$/',$rawToken))return null;
 $sql='SELECT id,session_id,student_id,pin_attempts,blocked_until FROM sociometry_connections WHERE session_id=:session_id AND connection_token_hash=:token_hash LIMIT 1'.($lock?' FOR UPDATE':'');
 $stmt=$pdo->prepare($sql);$stmt->execute(['session_id'=>$sessionId,'token_hash'=>hash('sha256',$rawToken)]);
 return $stmt->fetch()?:null;
}
try{
 $pdo=psyspace_db();$method=$_SERVER['REQUEST_METHOD']??'';
 if($method==='GET'){
  $token=trim((string)($_GET['token']??''));$session=sociometry_session($pdo,$token);
  if(!$session)psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404);
  psyspace_json(['ok'=>true,'class_name'=>$session['class_name'],'title'=>$session['title']]);
 }
 if($method!=='POST'){header('Allow: GET, POST');psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);}
 psyspace_check_same_origin();$input=psyspace_read_json();
 $token=trim((string)($input['token']??''));$session=sociometry_session($pdo,$token);
 if(!$session)psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404);
 $sessionId=(int)$session['id'];$action=(string)($input['action']??'submit');
 $connectionToken=trim((string)($input['connection_token']??''));
 if($action==='connect'){
  $connection=null;
  if($connectionToken!=='')$connection=sociometry_connection($pdo,$sessionId,$connectionToken);
  if($connection){
   $pdo->prepare('UPDATE sociometry_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
   psyspace_json(['ok'=>true,'connection_token'=>$connectionToken,'connections_open'=>(bool)$session['connections_open'],'identified'=>(bool)$connection['student_id']]);
  }
  if(!(bool)$session['connections_open'])psyspace_json(['ok'=>false,'error'=>'connections_closed'],409);
  $connectionToken=bin2hex(random_bytes(32));
  $insert=$pdo->prepare('INSERT INTO sociometry_connections (session_id,connection_token_hash) VALUES (:session_id,:token_hash)');
  $insert->execute(['session_id'=>$sessionId,'token_hash'=>hash('sha256',$connectionToken)]);
  psyspace_json(['ok'=>true,'connection_token'=>$connectionToken,'connections_open'=>true,'identified'=>false],201);
 }
 if($action==='heartbeat'){
  $connection=sociometry_connection($pdo,$sessionId,$connectionToken);
  if(!$connection)psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);
  $pdo->prepare('UPDATE sociometry_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
  psyspace_json(['ok'=>true]);
 }
 if($action==='pin'){
  if(!preg_match('/^\\d{8}$/',(string)($input['pin']??'')))psyspace_json(['ok'=>false,'error'=>'invalid_pin'],400);
  $pdo->beginTransaction();
  $connection=sociometry_connection($pdo,$sessionId,$connectionToken,true);
  if(!$connection){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);}
  if($connection['blocked_until']&&strtotime((string)$connection['blocked_until'])>time()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'pin_temporarily_blocked'],429);}
  $secret=sociometry_public_secret();$pin=(string)$input['pin'];
  // The PIN hash is keyed by its student id, so test the small class roster without exposing names.
  $candidate=$pdo->prepare('SELECT p.student_id,p.pin_hash,p.used_at FROM sociometry_pins p INNER JOIN students s ON s.id=p.student_id INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE p.session_id=:session_id AND s.is_active=1 AND h.class_id=:class_id FOR UPDATE');
  $candidate->execute(['session_id'=>$sessionId,'class_id'=>(int)$session['class_id']]);$matchedId=0;$matchedUsed=false;
  foreach($candidate->fetchAll() as $row){$expected=hash_hmac('sha256',$sessionId.':'.(int)$row['student_id'].':'.$pin,$secret);if(hash_equals((string)$row['pin_hash'],$expected)){$matchedId=(int)$row['student_id'];$matchedUsed=!empty($row['used_at']);break;}}
  if(!$matchedId){
   $attempts=(int)$connection['pin_attempts']+1;$blocked=$attempts>=8?date('Y-m-d H:i:s',time()+300):null;
   $pdo->prepare('UPDATE sociometry_connections SET pin_attempts=:attempts,blocked_until=:blocked,last_seen_at=NOW() WHERE id=:id')->execute(['attempts'=>$attempts,'blocked'=>$blocked,'id'=>(int)$connection['id']]);
   $pdo->commit();psyspace_json(['ok'=>false,'error'=>$blocked?'pin_temporarily_blocked':'invalid_pin'], $blocked?429:400);
  }
  if($matchedUsed){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
  if($connection['student_id']&&(int)$connection['student_id']!==$matchedId){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'connection_already_bound'],409);}
  $other=$pdo->prepare('SELECT id FROM sociometry_connections WHERE session_id=:session_id AND student_id=:student_id AND id<>:connection_id AND last_seen_at>=DATE_SUB(NOW(),INTERVAL 45 SECOND) LIMIT 1 FOR UPDATE');
  $other->execute(['session_id'=>$sessionId,'student_id'=>$matchedId,'connection_id'=>(int)$connection['id']]);
  if($other->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'pin_in_use'],409);}
  $existing=$pdo->prepare('SELECT id FROM sociometry_responses WHERE session_id=:session_id AND student_id=:student_id');
  $existing->execute(['session_id'=>$sessionId,'student_id'=>$matchedId]);
  if($existing->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
  $pdo->prepare('UPDATE sociometry_connections SET student_id=:student_id,pin_attempts=0,blocked_until=NULL,last_seen_at=NOW() WHERE id=:id')->execute(['student_id'=>$matchedId,'id'=>(int)$connection['id']]);
  $pdo->commit();$roster=$pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE h.class_id=:class_id AND s.is_active=1 ORDER BY s.display_name');$roster->execute(['class_id'=>(int)$session['class_id']]);psyspace_json(['ok'=>true,'identified'=>true,'student_id'=>$matchedId,'students'=>$roster->fetchAll()]);
 }
 if($action!=='submit')psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
 $questions=['seat_positive','seat_negative','birthday_positive','birthday_negative'];$answers=$input['answers']??null;
 if(!is_array($answers))psyspace_json(['ok'=>false,'error'=>'answers_required'],400);
 foreach($questions as $question){
  $ids=$answers[$question]??null;
  if(!is_array($ids)||count($ids)>3)psyspace_json(['ok'=>false,'error'=>'select_one_to_three'],400);
  $ids=array_map('intval',$ids);
  if(count(array_unique($ids))!==count($ids)||(count($ids)>0&&min($ids)<1))psyspace_json(['ok'=>false,'error'=>'invalid_choices'],400);
  $answers[$question]=$ids;
 }
 $pdo->beginTransaction();
 $lock=$pdo->prepare('SELECT id FROM sociometry_sessions WHERE id=:id AND status=\'open\' AND expires_at>NOW() FOR UPDATE');
 $lock->execute(['id'=>$sessionId]);if(!$lock->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404);}
 $connection=sociometry_connection($pdo,$sessionId,$connectionToken,true);
 if(!$connection||!(int)$connection['student_id']){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'pin_required'],403);}
 $studentId=(int)$connection['student_id'];
 $allIds=[];foreach($questions as $q){if(in_array($studentId,$answers[$q],true)){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'invalid_choices'],400);}$allIds=array_merge($allIds,$answers[$q]);}
 $allIds=array_values(array_unique($allIds));$marks=implode(',',array_fill(0,count($allIds),'?'));
 $check=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=? AND s.id IN ('.$marks.')');
 $check->execute(array_merge([(int)$session['class_id']],$allIds));
 if($allIds){$marks=implode(',',array_fill(0,count($allIds),'?'));
  $check=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=? AND s.id IN ('.$marks.')');
  $check->execute(array_merge([(int)$session['class_id']],$allIds));
  if((int)$check->fetchColumn()!==count($allIds)){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'choice_not_in_class'],400);}
 }
 $pin=$pdo->prepare('SELECT id,used_at FROM sociometry_pins WHERE session_id=:session_id AND student_id=:student_id FOR UPDATE');
 $pin->execute(['session_id'=>$sessionId,'student_id'=>$studentId]);$pinRow=$pin->fetch();
 if(!$pinRow||$pinRow['used_at']){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
 $existing=$pdo->prepare('SELECT id FROM sociometry_responses WHERE session_id=:session_id AND student_id=:student_id');
 $existing->execute(['session_id'=>$sessionId,'student_id'=>$studentId]);
 if($existing->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
 $response=$pdo->prepare('INSERT INTO sociometry_responses (session_id,student_id) VALUES (:session_id,:student_id)');
 $response->execute(['session_id'=>$sessionId,'student_id'=>$studentId]);$responseId=(int)$pdo->lastInsertId();
 $insert=$pdo->prepare('INSERT INTO sociometry_choices (response_id,question_code,chosen_student_id) VALUES (:response_id,:question_code,:chosen_student_id)');
 foreach($questions as $q)foreach($answers[$q] as $chosenId)$insert->execute(['response_id'=>$responseId,'question_code'=>$q,'chosen_student_id'=>$chosenId]);
 $pdo->prepare('UPDATE sociometry_pins SET used_at=NOW() WHERE id=:id')->execute(['id'=>(int)$pinRow['id']]);
 $pdo->commit();psyspace_json(['ok'=>true]);
}catch(Throwable $e){
 if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();
 error_log('[PsySpace] Sociometry public failure: '.$e->getMessage());
 psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
