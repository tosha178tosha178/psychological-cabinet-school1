<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/method-catalog.php';

function sociometry_pin_secret(): string {
 $configPath=__DIR__.'/config.php';
 if(!is_file($configPath)||!is_readable($configPath)) throw new RuntimeException('PsySpace configuration is unavailable.');
 $config=require $configPath;
 $secret=is_array($config)?(string)($config['setup_key']??''):'';
 if(strlen($secret)<32||str_contains($secret,'ВПИШИТЕ_')) throw new RuntimeException('PIN encryption key is unavailable.');
 return $secret;
}
function sociometry_encrypt_pin(string $pin,string $secret): string {
 $key=hash('sha256',$secret,true);$nonce=random_bytes(12);$tag='';
 $cipher=openssl_encrypt($pin,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag);
 if($cipher===false) throw new RuntimeException('PIN encryption failed.');
 return base64_encode($nonce.$tag.$cipher);
}
function sociometry_decrypt_pin(string $encoded,string $secret): string {
 $raw=base64_decode($encoded,true);
 if($raw===false||strlen($raw)<29) throw new RuntimeException('PIN record is invalid.');
 $nonce=substr($raw,0,12);$tag=substr($raw,12,16);$cipher=substr($raw,28);
 $pin=openssl_decrypt($cipher,'aes-256-gcm',hash('sha256',$secret,true),OPENSSL_RAW_DATA,$nonce,$tag);
 if($pin===false) throw new RuntimeException('PIN decryption failed.');
 return $pin;
}

function sociometry_data_fingerprint(PDO $pdo,int $sessionId,int $classId): array {
 $sessionStmt=$pdo->prepare('SELECT status FROM sociometry_sessions WHERE id=:id AND class_id=:class_id');
 $sessionStmt->execute(['id'=>$sessionId,'class_id'=>$classId]);
 $status=(string)($sessionStmt->fetchColumn()?:'missing');
 $responsesStmt=$pdo->prepare('SELECT r.id,r.student_id,r.submitted_at,s.display_name FROM sociometry_responses r INNER JOIN students s ON s.id=r.student_id WHERE r.session_id=:id ORDER BY r.id');
 $responsesStmt->execute(['id'=>$sessionId]);$responses=$responsesStmt->fetchAll(PDO::FETCH_ASSOC);
 $choicesStmt=$pdo->prepare('SELECT ch.response_id,ch.question_code,ch.chosen_student_id,chosen.display_name AS chosen_name,chosen.gender AS chosen_gender FROM sociometry_choices ch INNER JOIN sociometry_responses r ON r.id=ch.response_id INNER JOIN students chosen ON chosen.id=ch.chosen_student_id WHERE r.session_id=:id ORDER BY ch.response_id,ch.question_code,ch.chosen_student_id');
 $choicesStmt->execute(['id'=>$sessionId]);$choices=$choicesStmt->fetchAll(PDO::FETCH_ASSOC);
 $rosterStmt=$pdo->prepare('SELECT s.id,s.display_name,s.gender FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id ORDER BY s.id');
 $rosterStmt->execute(['class_id'=>$classId]);$roster=$rosterStmt->fetchAll(PDO::FETCH_ASSOC);
 $conclusionStmt=$pdo->prepare('SELECT content,updated_at FROM sociometry_conclusions WHERE session_id=:id LIMIT 1');
 $conclusionStmt->execute(['id'=>$sessionId]);$conclusion=$conclusionStmt->fetch(PDO::FETCH_ASSOC)?:null;
 $payload=json_encode(['status'=>$status,'responses'=>$responses,'choices'=>$choices,'roster'=>$roster,'conclusion'=>$conclusion],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
 return ['fingerprint'=>hash('sha256',$payload),'response_count'=>count($responses),'status'=>$status];
}

$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','POST','PATCH'],true)){header('Allow: GET, POST, PATCH');psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);}
if($method!=='GET')psyspace_check_same_origin();
try{
 $pdo=psyspace_db();$user=psyspace_require_auth($pdo);
 // GET requests are read-only; release the PHP session lock so parallel search calls can run concurrently.
 if($method==='GET'&&session_status()===PHP_SESSION_ACTIVE)session_write_close();
 $canManageSociometry=psyspace_user_has_permission($pdo,$user,'diagnostics.manage');
 if($method!=='GET'){
  psyspace_require_csrf_header();
  psyspace_require_permission($pdo,$user,'diagnostics.manage');
 }
 psyspace_require_permission($pdo,$user,'classes.view');
 psyspace_require_permission($pdo,$user,'students.view');
 if($method==='GET'){
  if(!psyspace_user_has_permission($pdo,$user,'diagnostics.view') &&
     !psyspace_user_has_permission($pdo,$user,'diagnostics.manage')){
   psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
  }
  $classId=filter_var($_GET['class_id']??null,FILTER_VALIDATE_INT);
  if(!$classId||$classId<1)psyspace_json(['ok'=>false,'error'=>'invalid_class'],400);
  psyspace_require_class_access($pdo,$user,(int)$classId);
  $sessionId=filter_var($_GET['session_id']??null,FILTER_VALIDATE_INT);
  if($sessionId&&(string)($_GET['action']??'')==='wait_for_response'){
   $sessionStmt=$pdo->prepare('SELECT id,status FROM sociometry_sessions WHERE id=:id AND class_id=:class_id');
   $sessionStmt->execute(['id'=>(int)$sessionId,'class_id'=>(int)$classId]);$waitSession=$sessionStmt->fetch();
   if(!$waitSession)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
   $knownFingerprint=trim((string)($_GET['known_fingerprint']??''));
   $knownCount=max(0,(int)($_GET['known_count']??0));
   $deadline=microtime(true)+20;$snapshot=sociometry_data_fingerprint($pdo,(int)$sessionId,(int)$classId);
   do{
    if($knownFingerprint!=='' ? !hash_equals($knownFingerprint,$snapshot['fingerprint']) : $snapshot['response_count']!==$knownCount)break;
    usleep(900000);
    $snapshot=sociometry_data_fingerprint($pdo,(int)$sessionId,(int)$classId);
   }while(microtime(true)<$deadline);
   psyspace_json(['ok'=>true,'changed'=>$knownFingerprint!=='' ? !hash_equals($knownFingerprint,$snapshot['fingerprint']) : $snapshot['response_count']!==$knownCount,'response_count'=>$snapshot['response_count'],'fingerprint'=>$snapshot['fingerprint'],'status'=>$snapshot['status']]);
  }
  $readAction=(string)($_GET['action']??'');
  // Счётчики прохождения — безопасные read-only данные; PIN-коды и
  // управляющие действия остаются закрытыми для роли class_teacher.
  if($sessionId&&$readAction==='pin_status'){
   $sessionStmt=$pdo->prepare('SELECT id,class_id FROM sociometry_sessions WHERE id=:id AND class_id=:class_id');
   $sessionStmt->execute(['id'=>(int)$sessionId,'class_id'=>(int)$classId]);$session=$sessionStmt->fetch();
   if(!$session)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
   $completed=$pdo->prepare('SELECT COUNT(DISTINCT student_id) FROM sociometry_responses WHERE session_id=:id');
   $completed->execute(['id'=>(int)$sessionId]);
   $total=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id');
   $total->execute(['class_id'=>(int)$classId]);
   psyspace_json(['ok'=>true,'completed'=>(int)$completed->fetchColumn(),'students_total'=>(int)$total->fetchColumn()]);
  }
  if($sessionId&&$readAction==='connection_status'){
   $sessionStmt=$pdo->prepare('SELECT id,class_id,status,connections_open FROM sociometry_sessions WHERE id=:id AND class_id=:class_id');
   $sessionStmt->execute(['id'=>(int)$sessionId,'class_id'=>(int)$classId]);$session=$sessionStmt->fetch();
   if(!$session)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
   $active=$pdo->prepare('SELECT COUNT(*) FROM sociometry_connections WHERE session_id=:id AND last_seen_at>=DATE_SUB(NOW(),INTERVAL 45 SECOND)');
   $active->execute(['id'=>(int)$sessionId]);
   $total=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id');
   $total->execute(['class_id'=>(int)$classId]);
   $responded=$pdo->prepare('SELECT COUNT(*) FROM sociometry_responses WHERE session_id=:id');
   $responded->execute(['id'=>(int)$sessionId]);
   psyspace_json(['ok'=>true,'connections_open'=>(bool)$session['connections_open'],'connected'=>(int)$active->fetchColumn(),'students_total'=>(int)$total->fetchColumn(),'responded'=>(int)$responded->fetchColumn()]);
  }
  if($sessionId){
   $stmt=$pdo->prepare('SELECT id,class_id,title,status,created_at,expires_at,CASE WHEN :can_manage=1 AND status=\\'open\\' AND expires_at>NOW() THEN public_token ELSE NULL END AS public_token FROM sociometry_sessions WHERE id=:id AND class_id=:class_id');
   $stmt->execute(['can_manage'=>psyspace_user_has_permission($pdo,$user,'diagnostics.manage')?1:0,'id'=>(int)$sessionId,'class_id'=>(int)$classId]);$session=$stmt->fetch();
   if(!$session)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
   // Классный руководитель может читать текущие результаты и анализ
   // только своего назначенного класса; управляющие действия остаются закрыты.
   $responses=$pdo->prepare('SELECT r.id,r.student_id,s.display_name,r.submitted_at FROM sociometry_responses r INNER JOIN students s ON s.id=r.student_id WHERE r.session_id=:id ORDER BY s.display_name');
   $responses->execute(['id'=>(int)$sessionId]);$rows=$responses->fetchAll();
   $choices=$pdo->prepare('SELECT r.id AS response_id,ch.question_code,ch.chosen_student_id,chosen.display_name AS chosen_name,chosen.gender AS chosen_gender FROM sociometry_choices ch INNER JOIN sociometry_responses r ON r.id=ch.response_id INNER JOIN students chosen ON chosen.id=ch.chosen_student_id WHERE r.session_id=:id ORDER BY ch.question_code,chosen.display_name');
   $choices->execute(['id'=>(int)$sessionId]);$byResponse=[];$summary=[];
   foreach($choices->fetchAll() as $choice){
    $responseKey=(int)$choice['response_id'];$question=$choice['question_code'];$studentKey=(int)$choice['chosen_student_id'];
    $byResponse[$responseKey][$question][]=['student_id'=>$studentKey,'name'=>$choice['chosen_name'],'gender'=>$choice['chosen_gender']];
    if(!isset($summary[$question][$studentKey]))$summary[$question][$studentKey]=['student_id'=>$studentKey,'name'=>$choice['chosen_name'],'gender'=>$choice['chosen_gender'],'count'=>0];
    $summary[$question][$studentKey]['count']++;
   }
   foreach($rows as &$row){$row['answers']=[];foreach(['seat_positive','seat_negative','birthday_positive','birthday_negative'] as $q)$row['answers'][$q]=$byResponse[(int)$row['id']][$q]??[];}
   unset($row);
   foreach($summary as $question=>&$items){$items=array_values($items);usort($items,static fn($a,$b)=>$b['count']<=>$a['count']);}
   unset($items);
   $roster=$pdo->prepare('SELECT s.id,s.display_name,s.gender,CASE WHEN r.id IS NULL THEN 0 ELSE 1 END AS responded FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL LEFT JOIN sociometry_responses r ON r.student_id=s.id AND r.session_id=:session_id WHERE s.is_active=1 AND h.class_id=:class_id ORDER BY s.display_name');
   $roster->execute(['session_id'=>(int)$sessionId,'class_id'=>(int)$classId]);$classStudents=$roster->fetchAll();
   $count=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id');
   $count->execute(['class_id'=>(int)$classId]);
   psyspace_audit($pdo,$user,'sociometry.results.view','sociometry_session',(int)$sessionId);
   $dataSnapshot=sociometry_data_fingerprint($pdo,(int)$sessionId,(int)$classId);
   psyspace_json(['ok'=>true,'session'=>$session,'students_total'=>(int)$count->fetchColumn(),'class_students'=>$classStudents,'summary'=>$summary,'responses'=>$rows,'data_fingerprint'=>$dataSnapshot['fingerprint']]);
  }
  // Классный руководитель видит активные и завершённые тестирования.
  // Публичные токены не выдаются без diagnostics.manage.
  $sessionFilter='';
  $stmt=$pdo->prepare('SELECT d.id,d.title,d.status,d.created_at,d.closed_at,d.expires_at,d.connections_open,CASE WHEN d.status=\'open\' AND d.expires_at>NOW() THEN d.public_token ELSE NULL END AS public_token,(SELECT COUNT(*) FROM sociometry_responses r WHERE r.session_id=d.id) AS response_count,(SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=d.class_id) AS students_total FROM sociometry_sessions d WHERE d.class_id=:class_id AND NOT EXISTS (SELECT 1 FROM front_test_methods fm INNER JOIN front_test_sessions fs ON fs.id=fm.front_session_id WHERE fm.method_session_id=d.id AND fs.status=\'open\')'.$sessionFilter.' ORDER BY d.id DESC');
  $stmt->execute(['class_id'=>(int)$classId]);$sessions=$stmt->fetchAll();
  if(!$canManageSociometry){
   foreach($sessions as &$visibleSession)$visibleSession['public_token']=null;
   unset($visibleSession);
  }
  psyspace_json(['ok'=>true,'sessions'=>$sessions]);
 }
 $input=psyspace_read_json();
 if($method==='POST'){
  $classId=filter_var($input['class_id']??null,FILTER_VALIDATE_INT);$title=trim((string)($input['title']??'Социометрия'));
  psyspace_require_method_catalog_visible($pdo,'sociometry');
  if(!$classId||$classId<1||$title===''||psyspace_text_length($title)>150)psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
  psyspace_require_class_access($pdo,$user,(int)$classId);
  $count=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:id');
  $count->execute(['id'=>(int)$classId]);if((int)$count->fetchColumn()<2)psyspace_json(['ok'=>false,'error'=>'class_needs_two_students'],400);
  $token=bin2hex(random_bytes(32));
  $stmt=$pdo->prepare('INSERT INTO sociometry_sessions (class_id,created_by,title,public_token,status,expires_at,connections_open) VALUES (:class_id,:created_by,:title,:token,\'open\',DATE_ADD(NOW(),INTERVAL 30 DAY),1)');
  $stmt->execute(['class_id'=>(int)$classId,'created_by'=>(int)$user['id'],'title'=>$title,'token'=>$token]);
  $id=(int)$pdo->lastInsertId();psyspace_audit($pdo,$user,'sociometry.session.create','sociometry_session',$id);
  psyspace_json(['ok'=>true,'session_id'=>$id,'token'=>$token,'url'=>'sociometry.html?token='.$token],201);
 }
 $sessionId=filter_var($input['session_id']??null,FILTER_VALIDATE_INT);
 if(!$sessionId||$sessionId<1)psyspace_json(['ok'=>false,'error'=>'invalid_session'],400);
 $stmt=$pdo->prepare('SELECT class_id,status,expires_at FROM sociometry_sessions WHERE id=:id');
 $stmt->execute(['id'=>(int)$sessionId]);$session=$stmt->fetch();
 if(!$session)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
 $classId=(int)$session['class_id'];psyspace_require_class_access($pdo,$user,$classId);
 $action=(string)($input['action']??'close');
 if($action==='get_pins'){
  if($session['status']!=='open'||strtotime((string)$session['expires_at'])<time())psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
  $secret=sociometry_pin_secret();
  $roster=$pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id ORDER BY s.display_name');
  $roster->execute(['class_id'=>$classId]);$students=$roster->fetchAll();
  $find=$pdo->prepare('SELECT pin_ciphertext,used_at FROM sociometry_pins WHERE session_id=:session_id AND student_id=:student_id');
  $insert=$pdo->prepare('INSERT INTO sociometry_pins (session_id,student_id,pin_hash,pin_ciphertext) VALUES (:session_id,:student_id,:pin_hash,:pin_ciphertext)');
  $recoveryFind=$pdo->prepare('SELECT recovery_pin_ciphertext FROM sociometry_pins WHERE session_id=:session_id AND student_id=:student_id');
  $recoverySave=$pdo->prepare('UPDATE sociometry_pins SET recovery_pin_hash=:hash,recovery_pin_ciphertext=:cipher WHERE session_id=:session_id AND student_id=:student_id');
  $items=[];
  foreach($students as $student){
   $studentId=(int)$student['id'];$find->execute(['session_id'=>(int)$sessionId,'student_id'=>$studentId]);$existing=$find->fetch();
   if(!$existing){
    $pin=(string)random_int(10000000,99999999);
    $hash=hash_hmac('sha256',(int)$sessionId.':'.$studentId.':'.$pin,$secret);
    $insert->execute(['session_id'=>(int)$sessionId,'student_id'=>$studentId,'pin_hash'=>$hash,'pin_ciphertext'=>sociometry_encrypt_pin($pin,$secret)]);
    $usedAt=null;
   }else{$pin=sociometry_decrypt_pin((string)$existing['pin_ciphertext'],$secret);$usedAt=$existing['used_at'];}
   $recoveryFind->execute(['session_id'=>(int)$sessionId,'student_id'=>$studentId]);$recoveryRow=$recoveryFind->fetch();
   if($recoveryRow&&!empty($recoveryRow['recovery_pin_ciphertext']))$recoveryPin=sociometry_decrypt_pin((string)$recoveryRow['recovery_pin_ciphertext'],$secret);
   else{$recoveryPin=(string)random_int(10000000,99999999);$recoveryHash=hash_hmac('sha256',(int)$sessionId.':'.$studentId.':'.$recoveryPin,$secret);$recoverySave->execute(['hash'=>$recoveryHash,'cipher'=>sociometry_encrypt_pin($recoveryPin,$secret),'session_id'=>(int)$sessionId,'student_id'=>$studentId]);}
   $items[]=['student_id'=>$studentId,'display_name'=>$student['display_name'],'pin'=>$pin,'recovery_pin'=>$recoveryPin,'used'=>(bool)$usedAt];
  }
  psyspace_audit($pdo,$user,'sociometry.session.pins.view','sociometry_session',(int)$sessionId);
  psyspace_json(['ok'=>true,'pins'=>$items]);
 }
 if($action==='open_connections'){
  if($session['status']!=='open'||strtotime((string)$session['expires_at'])<time())psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
  $update=$pdo->prepare('UPDATE sociometry_sessions SET connections_open=1 WHERE id=:id AND class_id=:class_id AND status=\'open\' AND expires_at>NOW()');
  $update->execute(['id'=>(int)$sessionId,'class_id'=>$classId]);
  psyspace_audit($pdo,$user,'sociometry.session.connections.reopen','sociometry_session',(int)$sessionId);
  psyspace_json(['ok'=>true]);
 }
 if($action==='close_connections'){
  if($session['status']!=='open')psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
  $pdo->prepare('UPDATE sociometry_sessions SET connections_open=0 WHERE id=:id AND class_id=:class_id')->execute(['id'=>(int)$sessionId,'class_id'=>$classId]);
  psyspace_audit($pdo,$user,'sociometry.session.connections.close','sociometry_session',(int)$sessionId);
  psyspace_json(['ok'=>true]);
 }
 if($action==='rotate_token'){
  if($session['status']!=='open'||strtotime((string)$session['expires_at'])<time())psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
  $token=bin2hex(random_bytes(32));$pdo->beginTransaction();
  $update=$pdo->prepare('UPDATE sociometry_sessions SET public_token=:token,connections_open=1 WHERE id=:id AND class_id=:class_id AND status=\'open\' AND expires_at>NOW()');
  $update->execute(['token'=>$token,'id'=>(int)$sessionId,'class_id'=>$classId]);
  if($update->rowCount()!==1){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);}
  $pdo->prepare('DELETE FROM sociometry_connections WHERE session_id=:id')->execute(['id'=>(int)$sessionId]);
  $pdo->commit();psyspace_audit($pdo,$user,'sociometry.session.token.rotate','sociometry_session',(int)$sessionId);
  psyspace_json(['ok'=>true,'token'=>$token,'url'=>'sociometry.html?token='.$token]);
 }
 if($action!=='close')psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
 $pdo->prepare('UPDATE sociometry_sessions SET status=\'closed\',closed_at=COALESCE(closed_at,NOW()),connections_open=0 WHERE id=:id AND class_id=:class_id')->execute(['id'=>(int)$sessionId,'class_id'=>$classId]);
 psyspace_audit($pdo,$user,'sociometry.session.close','sociometry_session',(int)$sessionId);psyspace_json(['ok'=>true]);
}catch(Throwable $e){
 if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();
 error_log('[PsySpace] Sociometry admin failure: '.$e->getMessage());
 psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
