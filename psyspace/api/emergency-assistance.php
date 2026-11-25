<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);
}
if ($method === 'POST') psyspace_check_same_origin();

function ea_staff(array $user): bool {
    return in_array((string)($user['role'] ?? ''), ['admin','psychologist'], true);
}
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (!ea_staff($user)) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
    if ($method === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $stmt = $pdo->query(
            "SELECT e.id,e.student_id,e.scenario_id,e.scenario_title,e.class_name,e.student_name,e.status,e.details_json,e.created_at,
                    u.full_name AS author_name
             FROM emergency_assistance_cases e LEFT JOIN users u ON u.id=e.user_id
             ORDER BY e.created_at DESC,e.id DESC LIMIT 300"
        );
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['details'] = json_decode((string)$row['details_json'], true) ?: [];
            unset($row['details_json']);
            $row['status_label'] = $row['status'] === 'follow_up' ? 'Требуется сопровождение' : 'Помощь оказана';
        }
        unset($row);
        psyspace_audit($pdo,$user,'emergency_assistance.list','school',null);
        psyspace_json(['ok'=>true,'cases'=>$rows]);
    }
    $payload = psyspace_read_json();
    $token = (string)($payload['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $known = (string)($_SESSION['psyspace_csrf'] ?? '');
    if ($known === '' || $token === '' || !hash_equals($known,$token)) psyspace_json(['ok'=>false,'error'=>'csrf_failed'],403);
    if (($payload['action'] ?? '') === 'delete_case') {
        if ((string)($user['role'] ?? '') !== 'admin') psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
        $caseId = (int)($payload['id'] ?? 0);
        if ($caseId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_case_id'],400);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $del = $pdo->prepare('DELETE FROM emergency_assistance_cases WHERE id=:id');
        $del->execute(['id'=>$caseId]);
        if ($del->rowCount() < 1) psyspace_json(['ok'=>false,'error'=>'case_not_found'],404);
        psyspace_audit($pdo,$user,'emergency_assistance.delete','emergency_assistance_case',$caseId);
        psyspace_json(['ok'=>true,'deleted_id'=>$caseId]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $scenarioId = trim((string)($payload['scenario_id'] ?? 'other'));
    $scenarioTitle = trim((string)($payload['scenario_title'] ?? 'Другая ситуация'));
    $status = (string)($payload['status'] ?? 'completed');
    if (!preg_match('/^[a-z0-9_-]{1,40}$/',$scenarioId) || $scenarioTitle === '' || mb_strlen($scenarioTitle,'UTF-8') > 180 || !in_array($status,['completed','follow_up'],true)) {
        psyspace_json(['ok'=>false,'error'=>'invalid_case_data'],400);
    }
    $studentId = isset($payload['student_id']) && (int)$payload['student_id'] > 0 ? (int)$payload['student_id'] : null;
    $className = mb_substr(trim((string)($payload['class_name'] ?? '')),0,80,'UTF-8');
    $studentName = mb_substr(trim((string)($payload['student_name'] ?? '')),0,180,'UTF-8');
    if ($studentId !== null) {
        psyspace_require_student_access($pdo,$user,$studentId);
        $stmt = $pdo->prepare("SELECT s.display_name,c.name AS class_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL INNER JOIN classes c ON c.id=h.class_id AND c.is_active=1 WHERE s.id=:id AND s.is_active=1 LIMIT 1");
        $stmt->execute(['id'=>$studentId]);
        $student = $stmt->fetch();
        if (!$student) psyspace_json(['ok'=>false,'error'=>'student_not_found'],404);
        $studentName = (string)$student['display_name'];
        $className = (string)$student['class_name'];
    }
    $details = $payload['details'] ?? [];
    if (!is_array($details)) psyspace_json(['ok'=>false,'error'=>'invalid_details'],400);
    $json = json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > 30000) psyspace_json(['ok'=>false,'error'=>'details_too_large'],400);
    $stmt = $pdo->prepare("INSERT INTO emergency_assistance_cases (user_id,student_id,scenario_id,scenario_title,class_name,student_name,status,details_json) VALUES (:user_id,:student_id,:scenario_id,:scenario_title,:class_name,:student_name,:status,:details)");
    $stmt->execute(['user_id'=>(int)$user['id'],'student_id'=>$studentId,'scenario_id'=>$scenarioId,'scenario_title'=>$scenarioTitle,'class_name'=>$className,'student_name'=>$studentName,'status'=>$status,'details'=>$json]);
    $id = (int)$pdo->lastInsertId();
    psyspace_audit($pdo,$user,'emergency_assistance.save','emergency_assistance_case',$id);
    psyspace_json(['ok'=>true,'id'=>$id],201);
} catch (Throwable $e) {
    error_log('[PsySpace emergency assistance] '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
