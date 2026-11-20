<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/diagnostics-delete-functions.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
psyspace_check_same_origin();

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    psyspace_require_csrf_header();
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'diagnostics.manage');

    $input = psyspace_read_json();
    $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
    $section = (string)($input['section'] ?? '');
    $password = (string)($input['admin_password'] ?? '');

    if (!$classId || $classId < 1 || !in_array($section, ['diagnostics', 'consultations', 'development', 'prevention'], true)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }
    psyspace_require_class_access($pdo, $user, (int)$classId);
    // Для остальных направлений пока существует только пустая папка без хранилища.
    if ($section !== 'diagnostics') {
        psyspace_json(['ok' => false, 'error' => 'section_not_ready'], 409);
    }
    psyspace_require_destructive_admin($pdo, $user, $password);

    $frontStmt = $pdo->prepare('SELECT id FROM front_test_sessions WHERE class_id = :class_id');
    $frontStmt->execute(['class_id' => (int)$classId]);
    $frontIds = array_map('intval', $frontStmt->fetchAll(PDO::FETCH_COLUMN));
    $sociometryStmt = $pdo->prepare('SELECT id FROM sociometry_sessions WHERE class_id = :class_id');
    $sociometryStmt->execute(['class_id' => (int)$classId]);
    $sociometryIds = array_map('intval', $sociometryStmt->fetchAll(PDO::FETCH_COLUMN));

    $methodTestIds = [];
    if (psyspace_delete_table_exists($pdo, 'method_test_sessions')) {
        $methodStmt = $pdo->prepare('SELECT id FROM method_test_sessions WHERE class_id = :class_id');
        $methodStmt->execute(['class_id' => (int)$classId]);
        $methodTestIds = array_map('intval', $methodStmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $pdo->beginTransaction();
    $frontDeleted = psyspace_delete_front_test_sessions($pdo, $frontIds);
    $sociometryDeleted = psyspace_delete_sociometry_sessions($pdo, $sociometryIds);
    $methodTestDeleted = psyspace_delete_method_test_sessions($pdo, $methodTestIds);
    psyspace_audit($pdo, $user, 'work.clear.diagnostics', 'class', (int)$classId);
    $pdo->commit();

    $deleted = array_sum($frontDeleted) + array_sum($sociometryDeleted) + array_sum($methodTestDeleted);
    psyspace_json([
        'ok' => true,
        'deleted' => $deleted,
        'front_test_sessions_deleted' => $frontDeleted['front_sessions'],
        'sociometry_sessions_deleted' => $sociometryDeleted['sessions'],
        'method_test_sessions_deleted' => $methodTestDeleted['sessions'],
        'responses_deleted' => $frontDeleted['responses'] + $sociometryDeleted['responses'] + $methodTestDeleted['responses'],
        'choices_deleted' => $frontDeleted['choices'] + $sociometryDeleted['choices']
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Work clear failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
