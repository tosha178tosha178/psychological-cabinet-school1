<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

psyspace_require_method('GET');

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);

    // Только агрегированное число: без ФИО и содержимого сопровождения.
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');

    $classId = isset($_GET['class_id']) ? filter_var($_GET['class_id'], FILTER_VALIDATE_INT) : null;
    if (isset($_GET['class_id']) && (!$classId || $classId < 1)) psyspace_json(['ok'=>false,'error'=>'invalid_class'],400);
    if ($classId !== null) psyspace_require_class_access($pdo, $user, (int)$classId);
    $isSchoolWide = psyspace_is_admin($user) || ($user['role'] ?? '') === 'psychologist';

    $sql = "SELECT COUNT(DISTINCT ss.student_id)
            FROM student_support ss
            INNER JOIN students s ON s.id = ss.student_id AND s.is_active = 1
            INNER JOIN student_class_history h ON h.student_id = s.id AND h.end_date IS NULL
            INNER JOIN classes c ON c.id = h.class_id AND c.is_active = 1
            WHERE ss.status IN ('new', 'in_progress')";

    $params = [];
    if ($classId !== null) {
        $sql .= ' AND h.class_id = :class_id';
        $params['class_id'] = (int)$classId;
    }
    if (!$isSchoolWide) {
        $sql .= ' AND EXISTS (
            SELECT 1
            FROM user_class_access a
            WHERE a.user_id = :user_id
              AND a.class_id = h.class_id
        )';
        $params['user_id'] = (int)$user['id'];
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    psyspace_json([
        'ok' => true,
        'total' => (int)$stmt->fetchColumn(),
        'scope' => $classId !== null ? 'class' : ($isSchoolWide ? 'school' : 'accessible_classes')
    ]);
} catch (Throwable $e) {
    error_log('[PsySpace] Student support count failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
