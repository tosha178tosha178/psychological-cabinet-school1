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
   $completed=false;
   if(!empty($connection['student_id'])){
    $done=$pdo->prepare('SELECT 1 FROM sociometry_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$done->execute(['sid'=>$sessionId,'student'=>(int)$connection['student_id']]);$completed=(bool)$done->fetchColumn();
    if(!$completed)$pdo->prepare('UPDATE sociometry_connections SET student_id=NULL,pin_attempts=0,blocked_until=NULL,last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
   }
   $pdo->prepare('UPDATE sociometry_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
   psyspace_json(['ok'=>true,'connection_token'=>$connectionToken,'connections_open'=>(bool)$session['connections_open'],'identified'=>false,'completed'=>$completed]);
  }
  // Существующие ученики могут повторно открыть QR даже после закрытия новых подключений.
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
 if($action==='register_identity'||$action==='resume_identity'){
  $surname=trim((string)($input['surname']??''));$secretWord=trim((string)($input['secret_word']??''));
  $surname=preg_replace('/\\s+/u',' ',$surname)??'';
  if($surname===''||mb_strlen($surname,'UTF-8')<2||mb_strlen($surname,'UTF-8')>100||$secretWord===''||mb_strlen($secretWord,'UTF-8')<3||mb_strlen($secretWord,'UTF-8')>100||strlen($secretWord)>72)psyspace_json(['ok'=>false,'error'=>'invalid_identity'],400);
  $surname=mb_strtolower(mb_strtoupper(mb_substr($surname,0,1,'UTF-8'),'UTF-8').mb_substr($surname,1,null,'UTF-8'),'UTF-8');
  $secretWord=mb_strtolower($secretWord,'UTF-8');
  $pdo->beginTransaction();$connection=sociometry_connection($pdo,$sessionId,$connectionToken,true);
  if(!$connection){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);}
  if($action==='register_identity'){
   $studentId=(int)($connection['student_id']??0);if(!$studentId){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'pin_required'],403);}
   $q=$pdo->prepare('SELECT surname_key,secret_word_hash FROM sociometry_pins WHERE session_id=:sid AND student_id=:student FOR UPDATE');$q->execute(['sid'=>$sessionId,'student'=>$studentId]);$identity=$q->fetch();
   if(!$identity){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_unavailable'],404);}
   if(!empty($identity['surname_key'])||!empty($identity['secret_word_hash'])){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_already_set'],409);}
   $same=$pdo->prepare('SELECT secret_word_hash FROM sociometry_pins WHERE session_id=:sid AND surname_key=:surname AND student_id<>:student');$same->execute(['sid'=>$sessionId,'surname'=>$surname,'student'=>$studentId]);
   foreach($same->fetchAll(PDO::FETCH_COLUMN) as $hash){if($hash&&password_verify($secretWord,(string)$hash)){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_conflict'],409);}}
   $pdo->prepare('UPDATE sociometry_pins SET surname_key=:surname,secret_word_hash=:hash WHERE session_id=:sid AND student_id=:student')->execute(['surname'=>$surname,'hash'=>password_hash($secretWord,PASSWORD_DEFAULT),'sid'=>$sessionId,'student'=>$studentId]);
  }else{
   if(!empty($connection['student_id'])){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_identified'],409);}
   $find=$pdo->prepare('SELECT p.student_id,p.secret_word_hash FROM sociometry_pins p INNER JOIN students st ON st.id=p.student_id AND st.is_active=1 INNER JOIN student_class_history h ON h.student_id=st.id AND h.end_date IS NULL AND h.class_id=:cid WHERE p.session_id=:sid AND p.surname_key=:surname');
   $find->execute(['cid'=>(int)$session['class_id'],'sid'=>$sessionId,'surname'=>$surname]);$studentId=0;
   foreach($find->fetchAll() as $candidate){if(!empty($candidate['secret_word_hash'])&&password_verify($secretWord,(string)$candidate['secret_word_hash'])){$studentId=(int)$candidate['student_id'];break;}}
   if(!$studentId){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_not_found'],401);}
   $done=$pdo->prepare('SELECT 1 FROM sociometry_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$done->execute(['sid'=>$sessionId,'student'=>$studentId]);$completed=(bool)$done->fetchColumn();
   $pdo->prepare('DELETE FROM sociometry_connections WHERE session_id=:sid AND student_id=:student AND id<>:id')->execute(['sid'=>$sessionId,'student'=>$studentId,'id'=>(int)$connection['id']]);
   $pdo->prepare('UPDATE sociometry_connections SET student_id=:student,pin_attempts=0,blocked_until=NULL,last_seen_at=NOW() WHERE id=:id')->execute(['student'=>$studentId,'id'=>(int)$connection['id']]);
  }
  if($action==='register_identity')$studentId=(int)$connection['student_id'];
  $pdo->commit();
  $roster=$pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE h.class_id=:class_id AND s.is_active=1 ORDER BY s.display_name');$roster->execute(['class_id'=>(int)$session['class_id']]);
  $progress=$pdo->prepare('SELECT current_step,answers_json FROM sociometry_progress WHERE session_id=:sid AND student_id=:student');$progress->execute(['sid'=>$sessionId,'student'=>$studentId]);$pr=$progress->fetch();
  $saved=['current_step'=>$pr?(int)$pr['current_step']:0,'answers'=>$pr?(json_decode((string)$pr['answers_json'],true)?:[]):[]];
  $done=$pdo->prepare('SELECT 1 FROM sociometry_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$done->execute(['sid'=>$sessionId,'student'=>$studentId]);
  psyspace_json(['ok'=>true,'student_id'=>$studentId,'students'=>$roster->fetchAll(),'completed'=>(bool)$done->fetchColumn(),'progress'=>$saved]);
 }
 if($action==='pin'){
  if(!preg_match('/^\\d{8}$/',(string)($input['pin']??'')))psyspace_json(['ok'=>false,'error'=>'invalid_pin'],400);
  $pdo->beginTransaction();
  $connection=sociometry_connection($pdo,$sessionId,$connectionToken,true);
  if(!$connection){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);}
  if($connection['blocked_until']&&strtotime((string)$connection['blocked_until'])>time()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'pin_temporarily_blocked'],429);}
  $secret=sociometry_public_secret();$pin=(string)$input['pin'];
  // The PIN hash is keyed by its student id, so test the small class roster without exposing names.
  $candidate=$pdo->prepare('SELECT p.student_id,p.pin_hash,p.recovery_pin_hash,p.used_at,p.surname_key,p.secret_word_hash FROM sociometry_pins p INNER JOIN students s ON s.id=p.student_id INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE p.session_id=:session_id AND s.is_active=1 AND h.class_id=:class_id FOR UPDATE');
  $candidate->execute(['session_id'=>$sessionId,'class_id'=>(int)$session['class_id']]);$matchedId=0;$matchedUsed=false;$isRecoveryPin=false;$matchedRow=null;
  foreach($candidate->fetchAll() as $row){$expected=hash_hmac('sha256',$sessionId.':'.(int)$row['student_id'].':'.$pin,$secret);$normalMatch=hash_equals((string)$row['pin_hash'],$expected);$recoveryMatch=!empty($row['recovery_pin_hash'])&&hash_equals((string)$row['recovery_pin_hash'],$expected);if($normalMatch||$recoveryMatch){$matchedId=(int)$row['student_id'];$matchedUsed=!empty($row['used_at']);$isRecoveryPin=$recoveryMatch&&!$normalMatch;$matchedRow=$row;break;}}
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
  if(!$isRecoveryPin&&!empty($matchedRow['surname_key'])&&!empty($matchedRow['secret_word_hash'])){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_required'],409);}
  $pdo->commit();$roster=$pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE h.class_id=:class_id AND s.is_active=1 ORDER BY s.display_name');$roster->execute(['class_id'=>(int)$session['class_id']]);
  $progress=$pdo->prepare('SELECT current_step,answers_json FROM sociometry_progress WHERE session_id=:sid AND student_id=:student');$progress->execute(['sid'=>$sessionId,'student'=>$matchedId]);$pr=$progress->fetch();
  psyspace_json(['ok'=>true,'identified'=>true,'needs_identity'=>!$isRecoveryPin&&(empty($matchedRow['surname_key'])||empty($matchedRow['secret_word_hash'])),'student_id'=>$matchedId,'students'=>$roster->fetchAll(),'progress'=>['current_step'=>$pr?(int)$pr['current_step']:0,'answers'=>$pr?(json_decode((string)$pr['answers_json'],true)?:[]):[]]]);
 }
 if($action==='save_progress'){
  $connection=sociometry_connection($pdo,$sessionId,$connectionToken);if(!$connection||empty($connection['student_id']))psyspace_json(['ok'=>false,'error'=>'identity_required'],403);
  $step=filter_var($input['current_step']??0,FILTER_VALIDATE_INT);$answers=$input['answers']??null;
  if($step===false||$step<0||$step>3||!is_array($answers))psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
  $allowed=['seat_positive','seat_negative','birthday_positive','birthday_negative'];
  foreach($allowed as $key){$ids=$answers[$key]??[];if(!is_array($ids)||count($ids)>3)psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);$ids=array_values(array_unique(array_map('intval',$ids)));if(count($ids)!==count($answers[$key]??[])||($ids&&min($ids)<1))psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);$answers[$key]=$ids;}
  $none=$input['none']??[];if(!is_array($none))$none=[];
  $payload=['answers'=>$answers,'none'=>$none];
  $q=$pdo->prepare('INSERT INTO sociometry_progress(session_id,student_id,current_step,answers_json) VALUES(:sid,:student,:step,:answers) ON DUPLICATE KEY UPDATE current_step=VALUES(current_step),answers_json=VALUES(answers_json)');
  $q->execute(['sid'=>$sessionId,'student'=>(int)$connection['student_id'],'step'=>$step,'answers'=>json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
  $pdo->prepare('UPDATE sociometry_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);psyspace_json(['ok'=>true,'saved'=>true]);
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
 $allIds=array_values(array_unique($allIds));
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
 $pdo->prepare('DELETE FROM sociometry_progress WHERE session_id=:sid AND student_id=:student')->execute(['sid'=>$sessionId,'student'=>$studentId]);
 $pdo->commit();psyspace_json(['ok'=>true]);
}catch(Throwable $e){
 if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();
 error_log('[PsySpace] Sociometry public failure: '.$e->getMessage());
 psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
