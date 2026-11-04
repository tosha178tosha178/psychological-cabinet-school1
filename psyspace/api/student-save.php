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

    $action = $input['action'] ?? '';
    $name = trim((string)($input['display_name'] ?? ''));
    $birthDate = $input['birth_date'] ?? null;
    $gender = $input['gender'] ?? 'Не указан';
    $notes = trim((string)($input['notes'] ?? ''));
    $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);

    if (!in_array($action, ['create', 'update'], true) || $name === '' ||
        psyspace_text_length($name) > 200 ||
        !in_array($gender, ['М', 'Ж', 'Не указан'], true) ||
        !$classId || $classId < 1 || psyspace_text_length($notes) > 10000) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }
    if ($birthDate !== null && $birthDate !== '') {
        $date = DateTime::createFromFormat('!Y-m-d', (string)$birthDate);
        if (!$date || $date->format('Y-m-d') !== $birthDate) psyspace_json(['ok' => false, 'error' => 'invalid_birth_date'], 400);
    } else {
        $birthDate = null;
    }
    psyspace_require_class_access($pdo, $user, (int)$classId);

    if ($action === 'create') {
        psyspace_require_permission($pdo, $user, 'classes.view');
        psyspace_require_permission($pdo, $user, 'students.view');
        psyspace_require_permission($pdo, $user, 'students.create');
        $pdo->beginTransaction();
        $classLock = $pdo->prepare('SELECT id FROM classes WHERE id = :id AND is_active = 1 FOR UPDATE');
        $classLock->execute(['id' => (int)$classId]);
        if (!$classLock->fetchColumn()) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $stmt = $pdo->prepare('INSERT INTO students (display_name, birth_date, gender, is_active, notes) VALUES (:name, :birth_date, :gender, 1, :notes)');
        $stmt->execute([
            'name' => $name,
            'birth_date' => $birthDate,
            'gender' => $gender,
            'notes' => $notes !== '' ? $notes : null
        ]);
        $studentId = (int)$pdo->lastInsertId();
        $history = $pdo->prepare('INSERT INTO student_class_history (student_id, class_id, start_date, end_date) VALUES (:student_id, :class_id, CURRENT_DATE(), NULL)');
        $history->execute(['student_id' => $studentId, 'class_id' => (int)$classId]);
        psyspace_audit($pdo, $user, 'student.create', 'student', $studentId);
        $pdo->commit();
        psyspace_json(['ok' => true, 'student_id' => $studentId], 201);
    }

    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'students.update');
    $studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$studentId || $studentId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
    psyspace_require_student_access($pdo, $user, (int)$studentId);

    $pdo->beginTransaction();
    $stmt = $pdo->prepare('UPDATE students SET display_name = :name, birth_date = :birth_date, gender = :gender, notes = :notes WHERE id = :id AND is_active = 1');
    $stmt->execute([
        'name' => $name,
        'birth_date' => $birthDate,
        'gender' => $gender,
        'notes' => $notes !== '' ? $notes : null,
        'id' => (int)$studentId
    ]);
    $exists = $pdo->prepare('SELECT 1 FROM students WHERE id = :id AND is_active = 1');
    $exists->execute(['id' => (int)$studentId]);
    if (!$exists->fetchColumn()) {
        $pdo->rollBack();
        psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
    }
    psyspace_audit($pdo, $user, 'student.update', 'student', (int)$studentId);
    $pdo->commit();
    psyspace_json(['ok' => true, 'student_id' => (int)$studentId]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Student save failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
