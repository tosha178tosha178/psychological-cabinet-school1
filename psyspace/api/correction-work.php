<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','POST'], true)) { header('Allow: GET, POST'); psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405); }
if ($method === 'POST') psyspace_check_same_origin();

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    // Администратор и психолог имеют одинаковый доступ к рабочему пространству коррекционной работы.
    if (!in_array(($user['role'] ?? ''), ['psychologist','admin'], true)) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
    if ($method === 'GET') {
        psyspace_require_permission($pdo,$user,'students.view');
        $caseId = filter_var($_GET['case_id'] ?? null,FILTER_VALIDATE_INT);
        $studentId = filter_var($_GET['student_id'] ?? null,FILTER_VALIDATE_INT);
        $direction = (string)($_GET['direction'] ?? '');
        if ($caseId) {
            $case = correction_case_access($pdo,$user,(int)$caseId);
            $entries=$pdo->prepare('SELECT id,plan_id,entry_type,event_date,duration_minutes,title,content,observation,outcome,next_steps,created_by,created_at FROM correction_entries WHERE case_id=:id ORDER BY event_date DESC,id DESC');
            $entries->execute(['id'=>(int)$caseId]);
            $plans=$pdo->prepare('SELECT id,plan_type,title,goal,tasks,start_date,end_date,status,created_by,created_at FROM correction_plans WHERE case_id=:id ORDER BY created_at DESC');
            $plans->execute(['id'=>(int)$caseId]);
            $metrics=$pdo->prepare('SELECT id,criterion,assessment,comment,assessed_at,created_by FROM correction_metrics WHERE case_id=:id ORDER BY assessed_at DESC,id DESC');
            $metrics->execute(['id'=>(int)$caseId]);
            $members=$pdo->prepare('SELECT m.user_id,m.access_level,u.full_name FROM correction_case_members m INNER JOIN users u ON u.id=m.user_id WHERE m.case_id=:id ORDER BY u.full_name');
            $members->execute(['id'=>(int)$caseId]);
            psyspace_audit($pdo,$user,'correction.case.view','correction_case',(int)$caseId);
            psyspace_json(['ok'=>true,'case'=>$case,'entries'=>$entries->fetchAll(),'plans'=>$plans->fetchAll(),'metrics'=>$metrics->fetchAll(),'members'=>$members->fetchAll()]);
        }
        $classId=filter_var($_GET['class_id']??null,FILTER_VALIDATE_INT);
        if ($classId && in_array($direction,['ovz','individual'],true)) {
            psyspace_require_class_access($pdo,$user,(int)$classId);
            $stmt=$pdo->prepare("SELECT s.id AS student_id,s.display_name,c.id,c.status,c.start_date,c.end_date,c.basis_json,c.goals,c.responsible_user_id,u.full_name AS responsible_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL INNER JOIN classes cl ON cl.id=h.class_id AND cl.is_active=1 LEFT JOIN correction_cases c ON c.student_id=s.id AND c.direction=:direction AND c.status IN ('active','paused') AND (:is_admin=1 OR c.responsible_user_id=:user OR EXISTS(SELECT 1 FROM correction_case_members m WHERE m.case_id=c.id AND m.user_id=:user_member)) LEFT JOIN users u ON u.id=c.responsible_user_id WHERE s.is_active=1 AND h.class_id=:class ORDER BY s.display_name,c.created_at DESC");
            $stmt->execute(['direction'=>$direction,'is_admin'=>(($user['role']??'')==='admin'?1:0),'user'=>(int)$user['id'],'user_member'=>(int)$user['id'],'class'=>(int)$classId]);
            psyspace_audit($pdo,$user,'correction.class.list','class',(int)$classId);
            psyspace_json(['ok'=>true,'students'=>$stmt->fetchAll()]);
        }
        if (!$studentId || !in_array($direction,['ovz','individual'],true)) psyspace_json(['ok'=>false,'error'=>'invalid_filter'],400);
        psyspace_require_student_access($pdo,$user,(int)$studentId);
        $stmt=$pdo->prepare('SELECT c.id,c.student_id,c.direction,c.status,c.start_date,c.end_date,c.basis_json,c.goals,c.responsible_user_id,u.full_name AS responsible_name,c.created_at FROM correction_cases c INNER JOIN users u ON u.id=c.responsible_user_id WHERE c.student_id=:student AND c.direction=:direction AND (:is_admin=1 OR c.responsible_user_id=:user OR EXISTS(SELECT 1 FROM correction_case_members m WHERE m.case_id=c.id AND m.user_id=:user_member)) ORDER BY c.created_at DESC');
        $stmt->execute(['student'=>(int)$studentId,'direction'=>$direction,'is_admin'=>(($user['role']??'')==='admin'?1:0),'user'=>(int)$user['id'],'user_member'=>(int)$user['id']]);
        psyspace_audit($pdo,$user,'correction.cases.list','student',(int)$studentId);
        psyspace_json(['ok'=>true,'cases'=>$stmt->fetchAll()]);
    }

    psyspace_require_csrf_header();
    $in=psyspace_read_json();
    $action=(string)($in['action']??'');
    if ($action==='create_case') {
        $student=(int)($in['student_id']??0); $direction=(string)($in['direction']??'');
        $start=(string)($in['start_date']??date('Y-m-d'));
        if ($student<1 || !in_array($direction,['ovz','individual'],true) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$start)) psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
        psyspace_require_permission($pdo,$user,'students.view'); psyspace_require_student_access($pdo,$user,$student);
        $basis=$in['basis']??[]; if (!is_array($basis)) psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
        $allowed=$direction==='ovz'?['pmpk_recommendations','adaptation','cognitive','emotional','communication','self_regulation','other']:['school_register','pdn','behavior','academic','emotional','adaptation','absences','family'];
        if (array_diff($basis,$allowed)) psyspace_json(['ok'=>false,'error'=>'invalid_basis'],400);
        $stmt=$pdo->prepare("INSERT INTO correction_cases(student_id,direction,status,start_date,basis_json,goals,responsible_user_id,created_by) VALUES(:student,:direction,'active',:start,:basis,:goals,:owner,:creator)");
        $stmt->execute(['student'=>$student,'direction'=>$direction,'start'=>$start,'basis'=>json_encode(array_values(array_unique($basis)),JSON_UNESCAPED_UNICODE),'goals'=>trim((string)($in['goals']??'')) ?: null,'owner'=>(int)$user['id'],'creator'=>(int)$user['id']]);
        $id=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO correction_case_members(case_id,user_id,access_level,assigned_by) VALUES(:case,:member,'full',:assigned)")->execute(['case'=>$id,'member'=>(int)$user['id'],'assigned'=>(int)$user['id']]);
        psyspace_audit($pdo,$user,'correction.case.create','correction_case',$id);
        psyspace_json(['ok'=>true,'case_id'=>$id]);
    }
    $caseId=(int)($in['case_id']??0);
    if ($caseId<1) psyspace_json(['ok'=>false,'error'=>'invalid_case'],400);
    $case=correction_case_access($pdo,$user,$caseId);
    if (in_array($action,['save_plan','add_member','add_metric'],true) && empty($case['can_manage'])) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
    if ($action==='save_plan') {
        $title=trim((string)($in['title']??'')); $type=(string)($in['plan_type']??'individual');
        if ($title==='' || psyspace_text_length($title)>200 || !in_array($type,['individual','program'],true)) psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
        $stmt=$pdo->prepare("INSERT INTO correction_plans(case_id,plan_type,title,goal,tasks,start_date,end_date,status,created_by) VALUES(:case,:type,:title,:goal,:tasks,:start,:end,'active',:user)");
        $stmt->execute(['case'=>$caseId,'type'=>$type,'title'=>$title,'goal'=>trim((string)($in['goal']??'')) ?: null,'tasks'=>trim((string)($in['tasks']??'')) ?: null,'start'=>$in['start_date']?:null,'end'=>$in['end_date']?:null,'user'=>(int)$user['id']]);
        psyspace_audit($pdo,$user,'correction.plan.create','correction_case',$caseId);
        psyspace_json(['ok'=>true,'plan_id'=>(int)$pdo->lastInsertId()]);
    }
    if ($action==='add_entry') {
        $title=trim((string)($in['title']??'')); $type=(string)($in['entry_type']??'other'); $date=(string)($in['event_date']??'');
        $types=['individual_session','group_session','conversation','observation','parent_meeting','teacher_meeting','consultation','council','other'];
        if ($title==='' || psyspace_text_length($title)>200 || !in_array($type,$types,true) || strtotime($date)===false) psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
        $stmt=$pdo->prepare('INSERT INTO correction_entries(case_id,plan_id,entry_type,event_date,duration_minutes,title,content,observation,outcome,next_steps,created_by) VALUES(:case,:plan,:type,:date,:duration,:title,:content,:observation,:outcome,:next,:user)');
        $stmt->execute(['case'=>$caseId,'plan'=>!empty($in['plan_id'])?(int)$in['plan_id']:null,'type'=>$type,'date'=>$date,'duration'=>!empty($in['duration_minutes'])?(int)$in['duration_minutes']:null,'title'=>$title,'content'=>trim((string)($in['content']??''))?:null,'observation'=>trim((string)($in['observation']??''))?:null,'outcome'=>trim((string)($in['outcome']??''))?:null,'next'=>trim((string)($in['next_steps']??''))?:null,'user'=>(int)$user['id']]);
        psyspace_audit($pdo,$user,'correction.entry.create','correction_case',$caseId);
        psyspace_json(['ok'=>true,'entry_id'=>(int)$pdo->lastInsertId()]);
    }
    if ($action==='add_metric') {
        $criterion=trim((string)($in['criterion']??'')); $assessment=trim((string)($in['assessment']??'')); $date=(string)($in['assessed_at']??date('Y-m-d'));
        if ($criterion==='' || $assessment==='' || psyspace_text_length($criterion)>180 || psyspace_text_length($assessment)>80 || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
        $stmt=$pdo->prepare('INSERT INTO correction_metrics(case_id,criterion,assessment,comment,assessed_at,created_by) VALUES(:case,:criterion,:assessment,:comment,:date,:user)');
        $stmt->execute(['case'=>$caseId,'criterion'=>$criterion,'assessment'=>$assessment,'comment'=>trim((string)($in['comment']??''))?:null,'date'=>$date,'user'=>(int)$user['id']]);
        psyspace_audit($pdo,$user,'correction.metric.create','correction_case',$caseId);
        psyspace_json(['ok'=>true,'metric_id'=>(int)$pdo->lastInsertId()]);
    }
    if ($action==='add_member') {
        $member=(int)($in['user_id']??0);
        $stmt=$pdo->prepare("SELECT id FROM users WHERE id=:id AND role='psychologist' AND is_active=1");
        $stmt->execute(['id'=>$member]);
        if (!$stmt->fetchColumn()) psyspace_json(['ok'=>false,'error'=>'invalid_member'],400);
        $pdo->prepare("INSERT INTO correction_case_members(case_id,user_id,access_level,assigned_by) VALUES(:case,:member,'entries',:by) ON DUPLICATE KEY UPDATE access_level='entries'")->execute(['case'=>$caseId,'member'=>$member,'by'=>(int)$user['id']]);
        psyspace_audit($pdo,$user,'correction.member.assign','correction_case',$caseId);
        psyspace_json(['ok'=>true]);
    }
    psyspace_json(['ok'=>false,'error'=>'unknown_action'],400);
} catch (Throwable $e) {
    error_log('[PsySpace] Correction work failure: '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}

function correction_case_access(PDO $pdo,array $user,int $caseId): array {
    $stmt=$pdo->prepare("SELECT c.*,u.full_name AS responsible_name,CASE WHEN :is_admin_manage=1 OR c.responsible_user_id=:owner_check THEN 1 WHEN EXISTS(SELECT 1 FROM correction_case_members m WHERE m.case_id=c.id AND m.user_id=:member_check AND m.access_level='full') THEN 1 ELSE 0 END AS can_manage FROM correction_cases c INNER JOIN users u ON u.id=c.responsible_user_id WHERE c.id=:id AND (:is_admin_filter=1 OR c.responsible_user_id=:owner_filter OR EXISTS(SELECT 1 FROM correction_case_members m WHERE m.case_id=c.id AND m.user_id=:member_filter)) LIMIT 1");
    $stmt->execute(['id'=>$caseId,'is_admin_manage'=>(($user['role']??'')==='admin'?1:0),'is_admin_filter'=>(($user['role']??'')==='admin'?1:0),'owner_check'=>(int)$user['id'],'member_check'=>(int)$user['id'],'owner_filter'=>(int)$user['id'],'member_filter'=>(int)$user['id']]);
    $case=$stmt->fetch();
    if (!$case) psyspace_json(['ok'=>false,'error'=>'not_found'],404);
    psyspace_require_student_access($pdo,$user,(int)$case['student_id']);
    return $case;
}
