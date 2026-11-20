<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
psyspace_require_method('GET');
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (($user['role'] ?? '') === 'class_teacher') {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    psyspace_require_permission($pdo, $user, 'students.view');
    $studentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$studentId || $studentId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
    psyspace_require_student_access($pdo, $user, (int)$studentId);

    $stmt = $pdo->prepare(
        'SELECT s.id, s.display_name, s.birth_date, s.gender, s.notes, h.class_id, c.name AS class_name
         FROM students s
         INNER JOIN student_class_history h ON h.student_id = s.id AND h.end_date IS NULL
         INNER JOIN classes c ON c.id = h.class_id
         WHERE s.id = :id AND s.is_active = 1 LIMIT 1'
    );
    $stmt->execute(['id' => (int)$studentId]);
    $student = $stmt->fetch();
    if (!$student) psyspace_json(['ok' => false, 'error' => 'not_found'], 404);

    psyspace_audit($pdo, $user, 'student.view', 'student', (int)$studentId);
    psyspace_json(['ok' => true, 'student' => $student]);
} catch (Throwable $e) {
    error_log('[PsySpace] Student detail failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
