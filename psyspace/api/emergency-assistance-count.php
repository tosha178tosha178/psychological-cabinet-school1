<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

psyspace_require_method('GET');

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (!in_array((string)($user['role'] ?? ''), ['admin','administrator','school_admin','psychologist'], true)) {
        psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    $classId = isset($_GET['class_id']) ? filter_var($_GET['class_id'], FILTER_VALIDATE_INT) : null;
    if (isset($_GET['class_id']) && (!$classId || $classId < 1)) {
        psyspace_json(['ok'=>false,'error'=>'invalid_class'],400);
    }
    if ($classId !== null) psyspace_require_class_access($pdo, $user, (int)$classId);

    // Return aggregate counts only. Do not expose case narratives, student names,
    // intervention details, or teacher alert content to the analytics dashboard.
    $caseSql = "SELECT COUNT(DISTINCT e.id)
                FROM emergency_assistance_cases e
                LEFT JOIN students s ON s.id = e.student_id
                LEFT JOIN student_class_history h ON h.student_id = s.id AND h.end_date IS NULL
                LEFT JOIN classes c ON c.id = h.class_id AND c.is_active = 1
                WHERE e.status = 'completed'";
    $alertSql = "SELECT COUNT(DISTINCT a.id)
                 FROM emergency_assistance_alerts a
                 LEFT JOIN emergency_assistance_alert_case_status cs ON cs.source_id = a.id
                 WHERE COALESCE(cs.status, 'in_progress') = 'completed'";
    $params = [];
    if ($classId !== null) {
        $caseSql .= ' AND (h.class_id = :case_class_id OR EXISTS (SELECT 1 FROM classes c2 WHERE c2.id = :case_class_id_name AND c2.name = e.class_name))';
        $alertSql .= ' AND EXISTS (SELECT 1 FROM classes c3 WHERE c3.id = :alert_class_id AND c3.name = a.class_name)';
        $params = ['case_class_id'=>(int)$classId,'case_class_id_name'=>(int)$classId,'alert_class_id'=>(int)$classId];
    }
    $caseStmt = $pdo->prepare($caseSql);
    $caseStmt->execute($classId === null ? [] : ['case_class_id'=>(int)$classId,'case_class_id_name'=>(int)$classId]);
    $caseTotal = (int)$caseStmt->fetchColumn();
    $alertStmt = $pdo->prepare($alertSql);
    $alertStmt->execute($classId === null ? [] : ['alert_class_id'=>(int)$classId]);
    $alertTotal = (int)$alertStmt->fetchColumn();

    psyspace_json([
        'ok'=>true,
        'total'=>$caseTotal + $alertTotal,
        'cases_total'=>$caseTotal,
        'teacher_alerts_total'=>$alertTotal,
        'scope'=>$classId === null ? 'school' : 'class',
        'class_id'=>$classId === null ? null : (int)$classId
    ]);
} catch (Throwable $e) {
    error_log('[PsySpace] Emergency assistance aggregate failure: '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
