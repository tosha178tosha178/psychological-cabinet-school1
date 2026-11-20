<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

psyspace_require_method('GET');

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');

    $isSchoolWide = psyspace_is_admin($user) || ($user['role'] ?? '') === 'psychologist';

    $sql = 'SELECT COUNT(DISTINCT s.id)
            FROM students s
            INNER JOIN student_class_history h ON h.student_id = s.id AND h.end_date IS NULL
            INNER JOIN classes c ON c.id = h.class_id AND c.is_active = 1
            WHERE s.is_active = 1';

    $params = [];
    if (!$isSchoolWide) {
        $sql .= ' AND EXISTS (
            SELECT 1
            FROM user_class_access a
            WHERE a.user_id = :user_id AND a.class_id = h.class_id
        )';
        $params['user_id'] = (int)$user['id'];
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    psyspace_json([
        'ok' => true,
        'total' => $total,
        'scope' => $isSchoolWide ? 'school' : 'accessible_classes'
    ]);
} catch (Throwable $e) {
    error_log('[PsySpace] Student count failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
