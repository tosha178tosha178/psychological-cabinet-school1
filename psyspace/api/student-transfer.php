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
    $targetClassId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$studentId || $studentId < 1 || !$targetClassId || $targetClassId < 1) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'students.update');
    psyspace_require_student_access($pdo, $user, (int)$studentId);
    psyspace_require_class_access($pdo, $user, (int)$targetClassId);

    $pdo->beginTransaction();
    $stmt = $pdo->prepare(
        'SELECT id, class_id
         FROM student_class_history
         WHERE student_id = :student_id AND end_date IS NULL
         ORDER BY id
         FOR UPDATE'
    );
    $stmt->execute(['student_id' => (int)$studentId]);
    $current = $stmt->fetchAll();
    if (count($current) !== 1) {
        $pdo->rollBack();
        psyspace_json(['ok' => false, 'error' => 'class_history_conflict'], 409);
    }
    if ((int)$current[0]['class_id'] === (int)$targetClassId) {
        $pdo->rollBack();
        psyspace_json(['ok' => false, 'error' => 'same_class'], 400);
    }

    $lockIds = [(int)$current[0]['class_id'], (int)$targetClassId];
    sort($lockIds);
    $classLocks = $pdo->prepare('SELECT id FROM classes WHERE id IN (?, ?) AND is_active = 1 ORDER BY id FOR UPDATE');
    $classLocks->execute($lockIds);
    if (count($classLocks->fetchAll()) !== 2 || !psyspace_user_has_class_access($pdo, $user, (int)$current[0]['class_id']) || !psyspace_user_has_class_access($pdo, $user, (int)$targetClassId)) {
        $pdo->rollBack();
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }

    $close = $pdo->prepare('UPDATE student_class_history SET end_date = CURRENT_DATE() WHERE id = :id AND end_date IS NULL');
    $close->execute(['id' => (int)$current[0]['id']]);
    if ($close->rowCount() !== 1) {
        $pdo->rollBack();
        psyspace_json(['ok' => false, 'error' => 'class_history_conflict'], 409);
    }
    $insert = $pdo->prepare('INSERT INTO student_class_history (student_id, class_id, start_date, end_date) VALUES (:student_id, :class_id, CURRENT_DATE(), NULL)');
    $insert->execute(['student_id' => (int)$studentId, 'class_id' => (int)$targetClassId]);
    psyspace_audit($pdo, $user, 'student.transfer', 'student', (int)$studentId);
    $pdo->commit();
    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Student transfer failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
