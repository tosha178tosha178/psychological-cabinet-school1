<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['POST', 'PATCH'], true)) {
    header('Allow: POST, PATCH');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
psyspace_check_same_origin();
try {
    $pdo = psyspace_db();
    $admin = psyspace_require_auth($pdo);
    if (!psyspace_is_admin($admin)) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    psyspace_require_csrf_header();
    $input = psyspace_read_json();

    if ($method === 'POST') {
        $name = trim((string)($input['name'] ?? ''));
        $year = trim((string)($input['academic_year'] ?? ''));
        if ($name === '' || psyspace_text_length($name) > 50 || !preg_match('/^\d{4}-\d{4}$/', $year)) {
            psyspace_json(['ok' => false, 'error' => 'invalid_class_data'], 400);
        }
        $check = $pdo->prepare('SELECT 1 FROM classes WHERE name = :name AND academic_year = :year LIMIT 1');
        $check->execute(['name' => $name, 'year' => $year]);
        if ($check->fetchColumn()) psyspace_json(['ok' => false, 'error' => 'class_exists'], 409);

        $pdo->beginTransaction();
        $stmt = $pdo->prepare('INSERT INTO classes (name, academic_year, is_active) VALUES (:name, :year, 1)');
        $stmt->execute(['name' => $name, 'year' => $year]);
        $classId = (int)$pdo->lastInsertId();
        psyspace_audit($pdo, $admin, 'class.create', 'class', $classId);
        $pdo->commit();
        psyspace_json(['ok' => true, 'class_id' => $classId], 201);
    }

    $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
    $action = $input['action'] ?? '';
    if (!$classId || $classId < 1 || !in_array($action, ['activate', 'deactivate'], true)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }
    $check = $pdo->prepare('SELECT id FROM classes WHERE id = :id LIMIT 1');
    $check->execute(['id' => (int)$classId]);
    if (!$check->fetchColumn()) psyspace_json(['ok' => false, 'error' => 'not_found'], 404);

    $pdo->beginTransaction();
    $lockClass = $pdo->prepare('SELECT id FROM classes WHERE id = :id FOR UPDATE');
    $lockClass->execute(['id' => (int)$classId]);
    if (!$lockClass->fetchColumn()) {
        $pdo->rollBack();
        psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
    }

    if ($action === 'deactivate') {
        $students = $pdo->prepare(
            'SELECT COUNT(*)
             FROM students s
             INNER JOIN student_class_history h ON h.student_id = s.id AND h.end_date IS NULL
             WHERE s.is_active = 1 AND h.class_id = :class_id'
        );
        $students->execute(['class_id' => (int)$classId]);
        if ((int)$students->fetchColumn() > 0) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'class_has_active_students'], 409);
        }
    }

    $active = $action === 'activate' ? 1 : 0;
    $stmt = $pdo->prepare('UPDATE classes SET is_active = :active WHERE id = :id');
    $stmt->execute(['active' => $active, 'id' => (int)$classId]);
    psyspace_audit($pdo, $admin, 'class.' . $action, 'class', (int)$classId);
    $pdo->commit();
    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Class administration failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
