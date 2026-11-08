<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
psyspace_require_method('GET');
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    // Read-only search request: release the session lock before running queries.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');

    $classId = isset($_GET['class_id']) ? filter_var($_GET['class_id'], FILTER_VALIDATE_INT) : null;
    if (isset($_GET['class_id']) && (!$classId || $classId < 1)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
    }
    if ($classId !== null) psyspace_require_class_access($pdo, $user, (int)$classId);

    $search = trim((string)($_GET['q'] ?? ''));
    if (psyspace_text_length($search) > 100) psyspace_json(['ok' => false, 'error' => 'search_too_long'], 400);

    $sql = 'SELECT s.id, s.display_name, s.birth_date, s.gender, h.class_id, c.name AS class_name
            FROM students s
            INNER JOIN student_class_history h ON h.student_id = s.id AND h.end_date IS NULL
            INNER JOIN classes c ON c.id = h.class_id AND c.is_active = 1
            WHERE s.is_active = 1';
    $params = [];
    if (!psyspace_is_admin($user)) {
        $sql .= ' AND EXISTS (SELECT 1 FROM user_class_access a WHERE a.user_id = :user_id AND a.class_id = h.class_id)';
        $params['user_id'] = (int)$user['id'];
    }
    if ($classId !== null) {
        $sql .= ' AND h.class_id = :class_id';
        $params['class_id'] = (int)$classId;
    }
    if ($search !== '') {
        $sql .= ' AND s.display_name LIKE :search';
        $params['search'] = '%' . $search . '%';
    }
    $sql .= ' ORDER BY c.name, s.display_name LIMIT 200';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $students = $stmt->fetchAll();

    psyspace_audit($pdo, $user, 'students.list', 'class', $classId !== null ? (int)$classId : null);
    psyspace_json(['ok' => true, 'students' => $students]);
} catch (Throwable $e) {
    error_log('[PsySpace] Student list failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
