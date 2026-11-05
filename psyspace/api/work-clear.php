<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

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

    if (!$classId || $classId < 1 || !in_array($section, ['diagnostics', 'consultations', 'development', 'prevention'], true)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }

    psyspace_require_class_access($pdo, $user, (int)$classId);

    // These sections currently have folders only; their storage APIs and tables are not implemented yet.
    if ($section !== 'diagnostics') {
        psyspace_json(['ok' => false, 'error' => 'section_not_ready'], 409);
    }

    $countSessions = $pdo->prepare('SELECT COUNT(*) FROM sociometry_sessions WHERE class_id = :class_id');
    $countSessions->execute(['class_id' => (int)$classId]);
    $sessionsDeleted = (int)$countSessions->fetchColumn();

    $countResponses = $pdo->prepare(
        'SELECT COUNT(*)
         FROM sociometry_responses r
         INNER JOIN sociometry_sessions s ON s.id = r.session_id
         WHERE s.class_id = :class_id'
    );
    $countResponses->execute(['class_id' => (int)$classId]);
    $responsesDeleted = (int)$countResponses->fetchColumn();

    $countChoices = $pdo->prepare(
        'SELECT COUNT(*)
         FROM sociometry_choices ch
         INNER JOIN sociometry_responses r ON r.id = ch.response_id
         INNER JOIN sociometry_sessions s ON s.id = r.session_id
         WHERE s.class_id = :class_id'
    );
    $countChoices->execute(['class_id' => (int)$classId]);
    $choicesDeleted = (int)$countChoices->fetchColumn();

    $pdo->beginTransaction();

    $deleteChoices = $pdo->prepare(
        'DELETE ch
         FROM sociometry_choices ch
         INNER JOIN sociometry_responses r ON r.id = ch.response_id
         INNER JOIN sociometry_sessions s ON s.id = r.session_id
         WHERE s.class_id = :class_id'
    );
    $deleteChoices->execute(['class_id' => (int)$classId]);

    $deleteResponses = $pdo->prepare(
        'DELETE r
         FROM sociometry_responses r
         INNER JOIN sociometry_sessions s ON s.id = r.session_id
         WHERE s.class_id = :class_id'
    );
    $deleteResponses->execute(['class_id' => (int)$classId]);

    $tableExists = $pdo->prepare(
        'SELECT COUNT(*)
         FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :table_name'
    );
    foreach (['sociometry_pins', 'sociometry_connections'] as $tableName) {
        $tableExists->execute(['table_name' => $tableName]);
        if ((int)$tableExists->fetchColumn() > 0) {
            $deleteRelated = $pdo->prepare(
                'DELETE FROM ' . $tableName . '
                 WHERE session_id IN (SELECT id FROM sociometry_sessions WHERE class_id = :class_id)'
            );
            $deleteRelated->execute(['class_id' => (int)$classId]);
        }
    }

    $deleteSessions = $pdo->prepare('DELETE FROM sociometry_sessions WHERE class_id = :class_id');
    $deleteSessions->execute(['class_id' => (int)$classId]);

    psyspace_audit($pdo, $user, 'work.clear.diagnostics', 'class', (int)$classId);
    $pdo->commit();

    psyspace_json([
        'ok' => true,
        'deleted' => $sessionsDeleted + $responsesDeleted + $choicesDeleted,
        'sessions_deleted' => $sessionsDeleted,
        'responses_deleted' => $responsesDeleted,
        'choices_deleted' => $choicesDeleted
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[PsySpace] Work clear failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
