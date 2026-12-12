<?php
declare(strict_types=1);
require_once __DIR__.'/_init.php';
require_once __DIR__.'/permissions.php';
require_once __DIR__.'/method-definitions.php';
require_once __DIR__.'/method-catalog.php';

function method_admin_target_ids(array $session): array {
 $raw=$session['target_students_json']??null;
 if(!is_string($raw)||trim($raw)==='')return [];
 $ids=json_decode($raw,true);
 if(!is_array($ids))return [];
 $ids=array_values(array_unique(array_filter(array_map('intval',$ids),static fn($id)=>$id>0)));
 return $ids;
}
function method_admin_secret(): string {
 $path=__DIR__.'/config.php'; if(!is_file($path)||!is_readable($path)) throw new RuntimeException('Configuration unavailable');
 $cfg=require $path; $secret=is_array($cfg)?(string)($cfg['setup_key']??''):'';
 if(strlen($secret)<32||str_contains($secret,'ВПИШИТЕ_')) throw new RuntimeException('Secret unavailable');
 return $secret;
}
function method_admin_encrypt_pin(string $pin,string $secret): string {
 $nonce=random_bytes(12);$tag='';$cipher=openssl_encrypt($pin,'aes-256-gcm',hash('sha256',$secret,true),OPENSSL_RAW_DATA,$nonce,$tag);
 if($cipher===false)throw new RuntimeException('Encryption failed');return base64_encode($nonce.$tag.$cipher);
}
function method_admin_decrypt_pin(string $encoded,string $secret): string {
 $raw=base64_decode($encoded,true);if($raw===false||strlen($raw)<29)throw new RuntimeException('Invalid PIN record');
 $pin=openssl_decrypt(substr($raw,28),'aes-256-gcm',hash('sha256',$secret,true),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
 if($pin===false)throw new RuntimeException('PIN decryption failed');return $pin;
}
try{
 $pdo=psyspace_db();
 $targetColumn=$pdo->query("SHOW COLUMNS FROM method_test_sessions LIKE 'target_students_json'")->fetch(PDO::FETCH_ASSOC);
 if(!$targetColumn)$pdo->exec("ALTER TABLE method_test_sessions ADD COLUMN target_students_json LONGTEXT NULL");
 $http=$_SERVER['REQUEST_METHOD']??'GET';
 if(!in_array($http,['GET','POST','PATCH'],true)){header('Allow: GET, POST, PATCH');psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);}
 if($http!=='GET')psyspace_check_same_origin();
 $user=psyspace_require_auth($pdo);
 if($http==='GET'&&session_status()===PHP_SESSION_ACTIVE)session_write_close();
 psyspace_require_permission($pdo,$user,'classes.view');psyspace_require_permission($pdo,$user,'students.view');
 if($http==='GET'){
  if(!psyspace_user_has_permission($pdo,$user,'diagnostics.view')&&!psyspace_user_has_permission($pdo,$user,'diagnostics.manage'))psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
  $classId=filter_var($_GET['class_id']??null,FILTER_VALIDATE_INT);if(!$classId||$classId<1)psyspace_json(['ok'=>false,'error'=>'invalid_class'],400);
  psyspace_require_class_access($pdo,$user,(int)$classId);
  $sessionId=filter_var($_GET['session_id']??null,FILTER_VALIDATE_INT);
  $readAction=(string)($_GET['action']??'');
  if($sessionId&&$readAction==='wait_for_response'){
   $sessionStmt=$pdo->prepare('SELECT id,status,expires_at FROM method_test_sessions WHERE id=:id AND class_id=:class_id');
   $sessionStmt->execute(['id'=>(int)$sessionId,'class_id'=>(int)$classId]);$waitSession=$sessionStmt->fetch();
   if(!$waitSession)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
   $knownCount=max(0,(int)($_GET['known_count']??0));
   $countStmt=$pdo->prepare('SELECT COUNT(*) FROM method_test_responses WHERE session_id=:id');
   $deadline=microtime(true)+20;$currentCount=0;
   do{
    $countStmt->execute(['id'=>(int)$sessionId]);$currentCount=(int)$countStmt->fetchColumn();
    if($currentCount!==$knownCount||$waitSession['status']!=='open'||strtotime((string)$waitSession['expires_at'])<=time())break;
    usleep(700000);
    $statusStmt=$pdo->prepare('SELECT status,expires_at FROM method_test_sessions WHERE id=:id AND class_id=:class_id');
    $statusStmt->execute(['id'=>(int)$sessionId,'class_id'=>(int)$classId]);$freshStatus=$statusStmt->fetch();
    if(!$freshStatus)break;
    $waitSession['status']=(string)$freshStatus['status'];$waitSession['expires_at']=$freshStatus['expires_at'];
   }while(microtime(true)<$deadline);
   if(strtotime((string)$waitSession['expires_at'])<=time()&&$waitSession['status']==='open'){
    $pdo->prepare("UPDATE method_test_sessions SET status='closed',closed_at=COALESCE(closed_at,NOW()),connections_open=0 WHERE id=:id AND class_id=:class_id AND status='open'")->execute(['id'=>(int)$sessionId,'class_id'=>(int)$classId]);
    $waitSession['status']='closed';
   }
   psyspace_json(['ok'=>true,'changed'=>$currentCount!==$knownCount,'response_count'=>$currentCount,'status'=>$waitSession['status']]);
  }
  if($sessionId&&$readAction==='connection_status'){
   $q=$pdo->prepare('SELECT id,connections_open FROM method_test_sessions WHERE id=:id AND class_id=:cid');$q->execute(['id'=>(int)$sessionId,'cid'=>(int)$classId]);$session=$q->fetch();if(!$session)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
   $active=$pdo->prepare('SELECT COUNT(DISTINCT student_id) FROM method_test_connections WHERE session_id=:sid AND student_id IS NOT NULL AND last_seen_at>=DATE_SUB(NOW(),INTERVAL 45 SECOND)');$active->execute(['sid'=>(int)$sessionId]);
   $targetSession=$pdo->prepare('SELECT target_students_json FROM method_test_sessions WHERE id=:id');$targetSession->execute(['id'=>(int)$sessionId]);$targetRaw=$targetSession->fetchColumn();
   if(is_string($targetRaw)&&$targetRaw!==''){$targetDecoded=json_decode($targetRaw,true);$totalCount=is_array($targetDecoded)?count($targetDecoded):0;}
   else{$total=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:cid');$total->execute(['cid'=>(int)$classId]);$totalCount=(int)$total->fetchColumn();}
   $responded=$pdo->prepare('SELECT COUNT(*) FROM method_test_responses WHERE session_id=:sid');$responded->execute(['sid'=>(int)$sessionId]);
   psyspace_json(['ok'=>true,'connections_open'=>(bool)$session['connections_open'],'connected'=>(int)$active->fetchColumn(),'students_total'=>$totalCount,'responded'=>(int)$responded->fetchColumn()]);
  }
  if($sessionId&&$readAction==='pin_status'){
   $q=$pdo->prepare('SELECT id FROM method_test_sessions WHERE id=:id AND class_id=:cid');$q->execute(['id'=>(int)$sessionId,'cid'=>(int)$classId]);if(!$q->fetchColumn())psyspace_json(['ok'=>false,'error'=>'not_found'],404);
   $done=$pdo->prepare('SELECT COUNT(*) FROM method_test_responses WHERE session_id=:sid');$done->execute(['sid'=>(int)$sessionId]);
   $targetSession=$pdo->prepare('SELECT target_students_json FROM method_test_sessions WHERE id=:id');$targetSession->execute(['id'=>(int)$sessionId]);$targetRaw=$targetSession->fetchColumn();
   if(is_string($targetRaw)&&$targetRaw!==''){$targetDecoded=json_decode($targetRaw,true);$totalCount=is_array($targetDecoded)?count($targetDecoded):0;}
   else{$total=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:cid');$total->execute(['cid'=>(int)$classId]);$totalCount=(int)$total->fetchColumn();}
   psyspace_json(['ok'=>true,'completed'=>(int)$done->fetchColumn(),'students_total'=>$totalCount]);
  }
  if($sessionId){
   $q=$pdo->prepare('SELECT id,class_id,method_key,title,status,created_at,closed_at,expires_at,target_students_json,CASE WHEN :can_manage=1 AND status=\'open\' AND expires_at>NOW() THEN public_token ELSE NULL END AS public_token FROM method_test_sessions WHERE id=:id AND class_id=:class_id');
   $q->execute(['can_manage'=>psyspace_user_has_permission($pdo,$user,'diagnostics.manage')?1:0,'id'=>(int)$sessionId,'class_id'=>(int)$classId]);$session=$q->fetch();if(!$session)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
   $def=psyspace_method_definition($pdo,(string)$session['method_key']);if(!$def)psyspace_json(['ok'=>false,'error'=>'method_unavailable'],404);
   $q=$pdo->prepare('SELECT r.student_id,s.display_name,s.gender,r.answers_json,r.score,r.submitted_at FROM method_test_responses r INNER JOIN students s ON s.id=r.student_id WHERE r.session_id=:sid ORDER BY s.display_name');$q->execute(['sid'=>(int)$sessionId]);$responses=$q->fetchAll();
   foreach($responses as &$r){$r['answers']=json_decode((string)$r['answers_json'],true)?:[];unset($r['answers_json']);}$responses=array_values($responses);unset($r);
   $targetIds=method_admin_target_ids($session);
   if($targetIds){
    $placeholders=implode(',',array_fill(0,count($targetIds),'?'));
    $q=$pdo->prepare('SELECT s.id,s.display_name,s.gender,CASE WHEN r.id IS NULL THEN 0 ELSE 1 END AS responded FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL LEFT JOIN method_test_responses r ON r.student_id=s.id AND r.session_id=? WHERE s.is_active=1 AND h.class_id=? AND s.id IN ('.$placeholders.') ORDER BY s.display_name');
    $q->execute(array_merge([(int)$sessionId,(int)$classId],$targetIds));
   }else{
    $q=$pdo->prepare('SELECT s.id,s.display_name,s.gender,CASE WHEN r.id IS NULL THEN 0 ELSE 1 END AS responded FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL LEFT JOIN method_test_responses r ON r.student_id=s.id AND r.session_id=:sid WHERE s.is_active=1 AND h.class_id=:cid ORDER BY s.display_name');
    $q->execute(['sid'=>(int)$sessionId,'cid'=>(int)$classId]);
   }
   $roster=$q->fetchAll();
   psyspace_audit($pdo,$user,'method_test.results.view','method_test_session',(int)$sessionId);
   psyspace_json(['ok'=>true,'session'=>$session,'method'=>$def,'responses'=>$responses,'roster'=>$roster,'students_total'=>count($roster)]);
  }
  $pdo->prepare("UPDATE method_test_sessions SET status='closed',closed_at=COALESCE(closed_at,NOW()),connections_open=0 WHERE class_id=:cid AND status='open' AND expires_at<=NOW()")->execute(['cid'=>(int)$classId]);
  $q=$pdo->prepare('SELECT d.id,d.method_key,d.title,d.status,d.created_at,d.closed_at,d.connections_open,CASE WHEN d.status=\'open\' AND d.expires_at>NOW() THEN d.public_token ELSE NULL END AS public_token,(SELECT COUNT(*) FROM method_test_responses r WHERE r.session_id=d.id) AS response_count,CASE WHEN d.target_students_json IS NOT NULL AND d.target_students_json<>\'\' THEN JSON_LENGTH(d.target_students_json) ELSE (SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=d.class_id) END AS students_total FROM method_test_sessions d WHERE d.class_id=:cid AND NOT EXISTS (SELECT 1 FROM front_test_methods fm WHERE fm.method_key=d.method_key AND fm.method_session_id=d.id) ORDER BY d.id DESC');
  $q->execute(['cid'=>(int)$classId]);psyspace_json(['ok'=>true,'sessions'=>$q->fetchAll()]);
 }
 psyspace_require_csrf_header();psyspace_require_permission($pdo,$user,'diagnostics.manage');$input=psyspace_read_json();
 if($http==='POST'){
  $classId=filter_var($input['class_id']??null,FILTER_VALIDATE_INT);$key=(string)($input['method_key']??'');$title=trim((string)($input['title']??''));
  $def=$key!==''?psyspace_method_definition($pdo,$key):null;if(!$classId||$classId<1||!$def||$title===''||psyspace_text_length($title)>150)psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
  psyspace_require_method_catalog_visible($pdo,$key);
  psyspace_require_class_access($pdo,$user,(int)$classId);
  $requestedIds=$input['student_ids']??[];
  if(!is_array($requestedIds))psyspace_json(['ok'=>false,'error'=>'invalid_students'],400);
  $requestedIds=array_values(array_unique(array_filter(array_map('intval',$requestedIds),static fn($id)=>$id>0)));
  if(count($requestedIds)>100)psyspace_json(['ok'=>false,'error'=>'too_many_students'],400);
  if($requestedIds){
   $marks=implode(',',array_fill(0,count($requestedIds),'?'));
   $valid=$pdo->prepare('SELECT s.id FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=? AND s.id IN ('.$marks.')');
   $valid->execute(array_merge([(int)$classId],$requestedIds));
   $validIds=array_map('intval',$valid->fetchAll(PDO::FETCH_COLUMN));
   sort($validIds);$expected=$requestedIds;sort($expected);
   if($validIds!==$expected)psyspace_json(['ok'=>false,'error'=>'students_not_in_class'],400);
  }else{
   $count=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:cid');$count->execute(['cid'=>(int)$classId]);
   if((int)$count->fetchColumn()<2)psyspace_json(['ok'=>false,'error'=>'class_needs_two_students'],400);
  }
  $token=bin2hex(random_bytes(32));$targetJson=$requestedIds?json_encode($requestedIds):null;
  $q=$pdo->prepare("INSERT INTO method_test_sessions(class_id,created_by,method_key,title,public_token,status,expires_at,connections_open,target_students_json) VALUES(:cid,:uid,:key,:title,:token,'open',DATE_ADD(NOW(),INTERVAL 30 DAY),1,:targets)");
  $q->execute(['cid'=>(int)$classId,'uid'=>(int)$user['id'],'key'=>$key,'title'=>$title,'token'=>$token,'targets'=>$targetJson]);$id=(int)$pdo->lastInsertId();
  psyspace_audit($pdo,$user,'method_test.session.create','method_test_session',$id);
  psyspace_json(['ok'=>true,'session_id'=>$id,'token'=>$token,'url'=>'/psyspace/method-test.html?token='.$token],201);
 }
 $sessionId=filter_var($input['session_id']??null,FILTER_VALIDATE_INT);if(!$sessionId||$sessionId<1)psyspace_json(['ok'=>false,'error'=>'invalid_session'],400);
 $q=$pdo->prepare('SELECT id,class_id,method_key,status,expires_at,connections_open,target_students_json FROM method_test_sessions WHERE id=:id');$q->execute(['id'=>(int)$sessionId]);$session=$q->fetch();if(!$session)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
 psyspace_require_class_access($pdo,$user,(int)$session['class_id']);$action=(string)($input['action']??'close');
 if($action==='get_pins'){
  if($session['status']!=='open'||strtotime((string)$session['expires_at'])<time())psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
  $secret=method_admin_secret();$targetIds=method_admin_target_ids($session);
  if($targetIds){$marks=implode(',',array_fill(0,count($targetIds),'?'));$q=$pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=? AND s.id IN ('.$marks.') ORDER BY s.display_name');$q->execute(array_merge([(int)$session['class_id']],$targetIds));}
  else{$q=$pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:cid ORDER BY s.display_name');$q->execute(['cid'=>(int)$session['class_id']]);}
  $find=$pdo->prepare('SELECT pin_ciphertext,used_at FROM method_test_pins WHERE session_id=:sid AND student_id=:student');$insert=$pdo->prepare('INSERT INTO method_test_pins(session_id,student_id,pin_hash,pin_ciphertext) VALUES(:sid,:student,:hash,:cipher)');
  $recoveryFind=$pdo->prepare('SELECT recovery_pin_ciphertext FROM method_test_pins WHERE session_id=:sid AND student_id=:student');
  $recoverySave=$pdo->prepare('UPDATE method_test_pins SET recovery_pin_hash=:hash,recovery_pin_ciphertext=:cipher WHERE session_id=:sid AND student_id=:student');$items=[];
  foreach($q->fetchAll() as $student){$sid=(int)$student['id'];$find->execute(['sid'=>(int)$sessionId,'student'=>$sid]);$old=$find->fetch();
   if($old){$pin=method_admin_decrypt_pin((string)$old['pin_ciphertext'],$secret);$used=(bool)$old['used_at'];}
   else{$pin=(string)random_int(10000000,99999999);$hash=hash_hmac('sha256',(int)$sessionId.':'.$sid.':'.$pin,$secret);$insert->execute(['sid'=>(int)$sessionId,'student'=>$sid,'hash'=>$hash,'cipher'=>method_admin_encrypt_pin($pin,$secret)]);$used=false;}
   $recoveryFind->execute(['sid'=>(int)$sessionId,'student'=>$sid]);$recoveryRow=$recoveryFind->fetch();
   if($recoveryRow&&!empty($recoveryRow['recovery_pin_ciphertext']))$recoveryPin=method_admin_decrypt_pin((string)$recoveryRow['recovery_pin_ciphertext'],$secret);
   else{$recoveryPin=(string)random_int(10000000,99999999);$recoveryHash=hash_hmac('sha256',(int)$sessionId.':'.$sid.':'.$recoveryPin,$secret);$recoverySave->execute(['hash'=>$recoveryHash,'cipher'=>method_admin_encrypt_pin($recoveryPin,$secret),'sid'=>(int)$sessionId,'student'=>$sid]);}
   $items[]=['student_id'=>$sid,'display_name'=>$student['display_name'],'pin'=>$pin,'recovery_pin'=>$recoveryPin,'used'=>$used];
  }
  psyspace_audit($pdo,$user,'method_test.session.pins.view','method_test_session',(int)$sessionId);psyspace_json(['ok'=>true,'pins'=>$items]);
 }
 if($action==='save_answer_sheet_grade'){
  if((string)$session['method_key']!=='intellectual_lability')psyspace_json(['ok'=>false,'error'=>'invalid_method'],400);
  $studentId=filter_var($input['student_id']??null,FILTER_VALIDATE_INT);
  $grades=$input['grades']??null;
  if(!$studentId||$studentId<1||!is_array($grades)||count($grades)!==20)psyspace_json(['ok'=>false,'error'=>'invalid_grades'],400);
  $normalized=[];$allowed=['correct','wrong','review',''];
  for($i=1;$i<=20;$i++){
   $value=(string)($grades[(string)$i]??$grades[$i]??'');
   if(!in_array($value,$allowed,true))psyspace_json(['ok'=>false,'error'=>'invalid_grades'],400);
   $normalized[(string)$i]=$value;
  }
  $q=$pdo->prepare('SELECT answers_json FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');
  $q->execute(['sid'=>(int)$sessionId,'student'=>(int)$studentId]);$raw=$q->fetchColumn();
  if($raw===false)psyspace_json(['ok'=>false,'error'=>'response_not_found'],404);
  $answers=json_decode((string)$raw,true);if(!is_array($answers))$answers=[];
  if(!isset($answers['q1'])||!is_array($answers['q1']))$answers['q1']=[];
  $sources=[];foreach($normalized as $key=>$value)$sources[$key]='manual';
  $previous=$answers['q1']['processing']??[];
  $previous=is_array($previous)?$previous:[];
  $previous['grades']=$normalized;$previous['sources']=$sources;
  $previous['updated_at']=(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format(DateTimeInterface::ATOM);
  $previous['updated_by']=(int)$user['id'];
  $answers['q1']['processing']=$previous;
  $correct=count(array_filter($normalized,static fn($v)=>$v==='correct'));
  $wrong=count(array_filter($normalized,static fn($v)=>$v==='wrong'));
  $review=count(array_filter($normalized,static fn($v)=>$v==='review'));
  $pdo->prepare('UPDATE method_test_responses SET answers_json=:answers,score=:score WHERE session_id=:sid AND student_id=:student')
   ->execute(['answers'=>json_encode($answers,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'score'=>(float)$correct,'sid'=>(int)$sessionId,'student'=>(int)$studentId]);
  psyspace_audit($pdo,$user,'method_test.answer_sheet.grade','method_test_session',(int)$sessionId);
  psyspace_json(['ok'=>true,'correct'=>$correct,'wrong'=>$wrong,'review'=>$review,'ungraded'=>20-$correct-$wrong-$review]);
 }
 if($action==='save_answer_sheet_auto_grade'){
  if((string)$session['method_key']!=='intellectual_lability')psyspace_json(['ok'=>false,'error'=>'invalid_method'],400);
  $studentId=filter_var($input['student_id']??null,FILTER_VALIDATE_INT);
  $analysis=$input['analysis']??null;
  $grades=is_array($analysis)?($analysis['grades']??null):null;
  $details=is_array($analysis)?($analysis['details']??null):null;
  if(!$studentId||$studentId<1||!is_array($grades)||count($grades)!==20||!is_array($details))psyspace_json(['ok'=>false,'error'=>'invalid_analysis'],400);
  $normalized=[];$allowed=['correct','wrong','review'];
  for($i=1;$i<=20;$i++){
   $value=(string)($grades[(string)$i]??'');
   if(!in_array($value,$allowed,true))psyspace_json(['ok'=>false,'error'=>'invalid_analysis'],400);
   $normalized[(string)$i]=$value;
  }
  $q=$pdo->prepare('SELECT answers_json FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');
  $q->execute(['sid'=>(int)$sessionId,'student'=>(int)$studentId]);$raw=$q->fetchColumn();
  if($raw===false)psyspace_json(['ok'=>false,'error'=>'response_not_found'],404);
  $answers=json_decode((string)$raw,true);if(!is_array($answers))$answers=[];
  if(!isset($answers['q1'])||!is_array($answers['q1']))$answers['q1']=[];
  $previous=$answers['q1']['processing']??[];if(!is_array($previous))$previous=[];
  $merged=is_array($previous['grades']??null)?$previous['grades']:[];
  $sources=is_array($previous['sources']??null)?$previous['sources']:[];
  $applied=0;$preserved=0;
  for($i=1;$i<=20;$i++){
   $key=(string)$i;$source=(string)($sources[$key]??'');
   if(!empty($merged[$key])&&$source!=='auto'){$preserved++;continue;}
   $merged[$key]=$normalized[$key];$sources[$key]='auto';$applied++;
  }
  $correct=count(array_filter($merged,static fn($v)=>$v==='correct'));
  $wrong=count(array_filter($merged,static fn($v)=>$v==='wrong'));
  $review=count(array_filter($merged,static fn($v)=>$v==='review'));
  $answers['q1']['processing']=array_merge($previous,['grades'=>$merged,'sources'=>$sources,'auto_analysis'=>['version'=>(string)($analysis['version']??'local'),'engine'=>(string)($analysis['engine']??'Локальный анализ'),'analyzed_at'=>(string)($analysis['analyzed_at']??''),'details'=>$details],'updated_at'=>(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format(DateTimeInterface::ATOM),'updated_by'=>(int)$user['id']]);
  $pdo->prepare('UPDATE method_test_responses SET answers_json=:answers,score=:score WHERE session_id=:sid AND student_id=:student')
   ->execute(['answers'=>json_encode($answers,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'score'=>(float)$correct,'sid'=>(int)$sessionId,'student'=>(int)$studentId]);
  psyspace_audit($pdo,$user,'method_test.answer_sheet.auto_process','method_test_session',(int)$sessionId);
  psyspace_json(['ok'=>true,'correct'=>$correct,'wrong'=>$wrong,'review'=>$review,'ungraded'=>20-$correct-$wrong-$review,'applied'=>$applied,'preserved_manual'=>$preserved]);
 }
 if($action==='rotate_token'){
  if($session['status']!=='open'||strtotime((string)$session['expires_at'])<time())psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
  $token=bin2hex(random_bytes(32));
  $pdo->beginTransaction();
  $update=$pdo->prepare("UPDATE method_test_sessions SET public_token=:token,connections_open=1 WHERE id=:id AND class_id=:class_id AND status='open' AND expires_at>NOW()");
  $update->execute(['token'=>$token,'id'=>(int)$sessionId,'class_id'=>(int)$session['class_id']]);
  if($update->rowCount()!==1){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);}
  $pdo->prepare('DELETE FROM method_test_connections WHERE session_id=:id')->execute(['id'=>(int)$sessionId]);
  $pdo->commit();
  psyspace_audit($pdo,$user,'method_test.session.token.rotate','method_test_session',(int)$sessionId);
  psyspace_json(['ok'=>true,'token'=>$token,'url'=>'method-test.html?token='.$token]);
 }
 if($action==='close_connections'||$action==='open_connections'){
  if($session['status']!=='open'||strtotime((string)$session['expires_at'])<time())psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
  $open=$action==='open_connections'?1:0;
  $pdo->prepare('UPDATE method_test_sessions SET connections_open=:open WHERE id=:id')->execute(['open'=>$open,'id'=>(int)$sessionId]);
  psyspace_audit($pdo,$user,'method_test.session.connections.'.($open?'open':'close'),'method_test_session',(int)$sessionId);
  psyspace_json(['ok'=>true,'connections_open'=>(bool)$open]);
 }
 if($action==='close'){
  $pdo->prepare("UPDATE method_test_sessions SET status='closed',closed_at=COALESCE(closed_at,NOW()),connections_open=0 WHERE id=:id")->execute(['id'=>(int)$sessionId]);
  psyspace_audit($pdo,$user,'method_test.session.close','method_test_session',(int)$sessionId);psyspace_json(['ok'=>true]);
 }
 psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
}catch(Throwable $e){error_log('[PsySpace] Method test admin failure: '.$e->getMessage());psyspace_json(['ok'=>false,'error'=>'server_error'],500);}
