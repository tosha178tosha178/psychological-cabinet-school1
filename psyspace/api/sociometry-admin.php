<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','POST','PATCH'],true)){header('Allow: GET, POST, PATCH');psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);}
if($method!=='GET')psyspace_check_same_origin();
try{
 $pdo=psyspace_db(); $user=psyspace_require_auth($pdo);
 if($method!=='GET')psyspace_require_csrf_header();
 psyspace_require_permission($pdo,$user,'classes.view');
 psyspace_require_permission($pdo,$user,'students.view');
 psyspace_require_permission($pdo,$user,'diagnostics.manage');
 if($method==='GET'){
  $classId=filter_var($_GET['class_id']??null,FILTER_VALIDATE_INT);
  if(!$classId||$classId<1)psyspace_json(['ok'=>false,'error'=>'invalid_class'],400);
  psyspace_require_class_access($pdo,$user,(int)$classId);
  $sessionId=filter_var($_GET['session_id']??null,FILTER_VALIDATE_INT);
  if($sessionId){
   $stmt=$pdo->prepare('SELECT id,class_id,title,status,created_at,expires_at FROM sociometry_sessions WHERE id=:id AND class_id=:class_id');
   $stmt->execute(['id'=>(int)$sessionId,'class_id'=>(int)$classId]);$session=$stmt->fetch();
   if(!$session)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
   $responses=$pdo->prepare(
    'SELECT r.id,r.student_id,s.display_name,r.submitted_at
     FROM sociometry_responses r INNER JOIN students s ON s.id=r.student_id
     WHERE r.session_id=:id ORDER BY s.display_name'
   );$responses->execute(['id'=>(int)$sessionId]);
   $rows=$responses->fetchAll();
   $choices=$pdo->prepare(
    'SELECT r.id AS response_id,ch.question_code,ch.chosen_student_id,chosen.display_name AS chosen_name
     FROM sociometry_choices ch INNER JOIN sociometry_responses r ON r.id=ch.response_id
     INNER JOIN students chosen ON chosen.id=ch.chosen_student_id
     WHERE r.session_id=:id ORDER BY ch.question_code,chosen.display_name'
   );$choices->execute(['id'=>(int)$sessionId]);
   $byResponse=[];$summary=[];
   foreach($choices->fetchAll() as $choice){
    $responseKey=(int)$choice['response_id'];$question=$choice['question_code'];$studentKey=(int)$choice['chosen_student_id'];
    $byResponse[$responseKey][$question][]=['student_id'=>$studentKey,'name'=>$choice['chosen_name']];
    if(!isset($summary[$question][$studentKey]))$summary[$question][$studentKey]=['student_id'=>$studentKey,'name'=>$choice['chosen_name'],'count'=>0];
    $summary[$question][$studentKey]['count']++;
   }
   foreach($rows as &$row){$row['answers']=[];foreach(['seat_positive','seat_negative','birthday_positive','birthday_negative'] as $q)$row['answers'][$q]=$byResponse[(int)$row['id']][$q]??[];}
   unset($row);
   foreach($summary as $question=>&$items){$items=array_values($items);usort($items,static fn($a,$b)=>$b['count']<=>$a['count']);}
   unset($items);
   $roster=$pdo->prepare(
    'SELECT s.id,s.display_name,CASE WHEN r.id IS NULL THEN 0 ELSE 1 END AS responded
     FROM students s
     INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL
     LEFT JOIN sociometry_responses r ON r.student_id=s.id AND r.session_id=:session_id
     WHERE s.is_active=1 AND h.class_id=:class_id ORDER BY s.display_name'
   );
   $roster->execute(['session_id'=>(int)$sessionId,'class_id'=>(int)$classId]);
   $classStudents=$roster->fetchAll();
   $count=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id');
   $count->execute(['class_id'=>(int)$classId]);
   psyspace_audit($pdo,$user,'sociometry.results.view','sociometry_session',(int)$sessionId);
   psyspace_json(['ok'=>true,'session'=>$session,'students_total'=>(int)$count->fetchColumn(),'class_students'=>$classStudents,'summary'=>$summary,'responses'=>$rows]);
  }
  $stmt=$pdo->prepare(
   'SELECT d.id,d.title,d.status,d.created_at,d.expires_at,
    CASE WHEN d.status=\\'open\\' AND d.expires_at>NOW() THEN d.public_token ELSE NULL END AS public_token,
    (SELECT COUNT(*) FROM sociometry_responses r WHERE r.session_id=d.id) AS response_count,
    (SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=d.class_id) AS students_total
    FROM sociometry_sessions d WHERE d.class_id=:class_id ORDER BY d.id DESC'
  );$stmt->execute(['class_id'=>(int)$classId]);
  psyspace_json(['ok'=>true,'sessions'=>$stmt->fetchAll()]);
 }
 $input=psyspace_read_json();
 if($method==='POST'){
  $classId=filter_var($input['class_id']??null,FILTER_VALIDATE_INT);
  $title=trim((string)($input['title']??'Социометрия'));
  if(!$classId||$classId<1||$title===''||psyspace_text_length($title)>150)psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
  psyspace_require_class_access($pdo,$user,(int)$classId);
  $count=$pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:id');
  $count->execute(['id'=>(int)$classId]);
  if((int)$count->fetchColumn()<2)psyspace_json(['ok'=>false,'error'=>'class_needs_two_students'],400);
  $token=bin2hex(random_bytes(32));
  $stmt=$pdo->prepare('INSERT INTO sociometry_sessions (class_id,created_by,title,public_token,status,expires_at) VALUES (:class_id,:created_by,:title,:token,\'open\',DATE_ADD(NOW(),INTERVAL 30 DAY))');
  $stmt->execute(['class_id'=>(int)$classId,'created_by'=>(int)$user['id'],'title'=>$title,'token'=>$token]);
  $id=(int)$pdo->lastInsertId();
  psyspace_audit($pdo,$user,'sociometry.session.create','sociometry_session',$id);
  psyspace_json(['ok'=>true,'session_id'=>$id,'token'=>$token,'url'=>'sociometry.html?token='.$token],201);
 }
 $sessionId=filter_var($input['session_id']??null,FILTER_VALIDATE_INT);
 if(!$sessionId||$sessionId<1)psyspace_json(['ok'=>false,'error'=>'invalid_session'],400);
 $stmt=$pdo->prepare('SELECT class_id,status,expires_at FROM sociometry_sessions WHERE id=:id');
 $stmt->execute(['id'=>(int)$sessionId]);$session=$stmt->fetch();
 if(!$session)psyspace_json(['ok'=>false,'error'=>'not_found'],404);
 $classId=(int)$session['class_id'];
 psyspace_require_class_access($pdo,$user,$classId);
 $action=(string)($input['action']??'close');
 if($action==='rotate_token'){
  if($session['status']!=='open'||strtotime((string)$session['expires_at'])<time())psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
  $token=bin2hex(random_bytes(32));
  $update=$pdo->prepare('UPDATE sociometry_sessions SET public_token=:token WHERE id=:id AND class_id=:class_id AND status=\'open\' AND expires_at>NOW()');
  $update->execute(['token'=>$token,'id'=>(int)$sessionId,'class_id'=>$classId]);
  if($update->rowCount()!==1)psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
  psyspace_audit($pdo,$user,'sociometry.session.token.rotate','sociometry_session',(int)$sessionId);
  psyspace_json(['ok'=>true,'token'=>$token,'url'=>'sociometry.html?token='.$token]);
 }
 if($action!=='close')psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
 $pdo->prepare('UPDATE sociometry_sessions SET status=\'closed\' WHERE id=:id AND class_id=:class_id')->execute(['id'=>(int)$sessionId,'class_id'=>$classId]);
 psyspace_audit($pdo,$user,'sociometry.session.close','sociometry_session',(int)$sessionId);
 psyspace_json(['ok'=>true]);
}catch(Throwable $e){
 if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();
 error_log('[PsySpace] Sociometry admin failure: '.$e->getMessage());
 psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
