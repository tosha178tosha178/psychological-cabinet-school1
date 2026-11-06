<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

psyspace_require_method('POST');
psyspace_check_same_origin();

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    psyspace_require_permission($pdo, $user, 'students.view');

    // Permanent deletion is deliberately restricted to the system administrator.
    if (!psyspace_is_admin($user)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }

    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);
    $confirmName = trim((string)($input['confirm_name'] ?? ''));

    if (!$studentId || $studentId < 1 || $confirmName === '' || psyspace_text_length($confirmName) > 200) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }

    psyspace_require_student_access($pdo, $user, (int)$studentId);

    $pdo->beginTransaction();

    $studentStmt = $pdo->prepare(
        'SELECT id, display_name
         FROM students
         WHERE id = :id AND is_active = 1
         LIMIT 1
         FOR UPDATE'
    );
    $studentStmt->execute(['id' => (int)$studentId]);
    $student = $studentStmt->fetch();

    if (!$student) {
        $pdo->rollBack();
        psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
    }

    if (!hash_equals((string)$student['display_name'], $confirmName)) {
        $pdo->rollBack();
        psyspace_json(['ok' => false, 'error' => 'confirmation_mismatch'], 400);
    }

    // Preserve the shared sociometry sessions and every other student's response.
    // Remove both this student's answers and incoming nominations of this student.
    $deleteChoices = $pdo->prepare(
        'DELETE FROM sociometry_choices
         WHERE chosen_student_id = :chosen_student_id
            OR response_id IN (
                SELECT id FROM sociometry_responses WHERE student_id = :response_student_id
            )'
    );
    $deleteChoices->execute([
        'chosen_student_id' => (int)$studentId,
        'response_student_id' => (int)$studentId,
    ]);

    $deleteResponses = $pdo->prepare('DELETE FROM sociometry_responses WHERE student_id = :id');
    $deleteResponses->execute(['id' => (int)$studentId]);

    $deletePins = $pdo->prepare('DELETE FROM sociometry_pins WHERE student_id = :id');
    $deletePins->execute(['id' => (int)$studentId]);

    $deleteConnections = $pdo->prepare('DELETE FROM sociometry_connections WHERE student_id = :id');
    $deleteConnections->execute(['id' => (int)$studentId]);

    $deleteSupport = $pdo->prepare('DELETE FROM student_support WHERE student_id = :id');
    $deleteSupport->execute(['id' => (int)$studentId]);

    $deleteContacts = $pdo->prepare('DELETE FROM student_contacts WHERE student_id = :id');
    $deleteContacts->execute(['id' => (int)$studentId]);

    $deleteHistory = $pdo->prepare('DELETE FROM student_class_history WHERE student_id = :id');
    $deleteHistory->execute(['id' => (int)$studentId]);

    // Keep the audit event even though the student record itself is removed.
    psyspace_audit($pdo, $user, 'student.delete_permanent', 'student', (int)$studentId);

    $deleteStudent = $pdo->prepare('DELETE FROM students WHERE id = :id AND is_active = 1');
    $deleteStudent->execute(['id' => (int)$studentId]);

    if ($deleteStudent->rowCount() !== 1) {
        throw new RuntimeException('Student row was not deleted.');
    }

    $pdo->commit();
    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[PsySpace] Permanent student deletion failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
