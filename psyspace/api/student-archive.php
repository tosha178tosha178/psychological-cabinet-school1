<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
psyspace_require_method('POST');
psyspace_check_same_origin();
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$studentId || $studentId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'students.archive');
    psyspace_require_student_access($pdo, $user, (int)$studentId);
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('UPDATE students SET is_active = 0 WHERE id = :id AND is_active = 1');
    $stmt->execute(['id' => (int)$studentId]);
    if ($stmt->rowCount() > 0) {
        $history = $pdo->prepare('UPDATE student_class_history SET end_date = CURRENT_DATE() WHERE student_id = :id AND end_date IS NULL');
        $history->execute(['id' => (int)$studentId]);
        psyspace_audit($pdo, $user, 'student.archive', 'student', (int)$studentId);
    }
    $pdo->commit();
    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Student archive failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
