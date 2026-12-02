<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
psyspace_require_method('GET');
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');

    $sql = 'SELECT c.id, c.name,
                   COUNT(DISTINCT CASE WHEN s.is_active = 1 THEN s.id END) AS students_count
            FROM classes c
            LEFT JOIN student_class_history h ON h.class_id = c.id AND h.end_date IS NULL
            LEFT JOIN students s ON s.id = h.student_id
            WHERE c.is_active = 1';
    $params = [];
    if (!psyspace_is_admin($user) && ($user['role'] ?? '') !== 'psychologist') {
        $sql .= ' AND EXISTS (SELECT 1 FROM user_class_access a WHERE a.user_id = :user_id AND a.class_id = c.id)';
        $params['user_id'] = (int)$user['id'];
    }
    $sql .= ' GROUP BY c.id, c.name ORDER BY CAST(c.name AS UNSIGNED), c.name';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $classes = $stmt->fetchAll();

    $totalStudents = 0;
    $classStats = [];
    foreach ($classes as $class) {
        $name = trim((string)$class['name']);
        $match = [];
        preg_match('/^(10|11|[1-9])/', $name, $match);
        $grade = isset($match[1]) ? (int)$match[1] : 0;
        $level = $grade >= 1 && $grade <= 4 ? 'primary' : ($grade >= 5 && $grade <= 9 ? 'middle' : ($grade >= 10 && $grade <= 11 ? 'senior' : 'other'));
        $count = (int)$class['students_count'];
        $totalStudents += $count;
        $classStats[] = ['id' => (int)$class['id'], 'name' => $name, 'level' => $level, 'students_count' => $count];
    }

    psyspace_json([
        'ok' => true,
        'total_students' => $totalStudents,
        'total_classes' => count($classStats),
        'classes' => $classStats
    ]);
} catch (Throwable $e) {
    error_log('[PsySpace] Student stats failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
