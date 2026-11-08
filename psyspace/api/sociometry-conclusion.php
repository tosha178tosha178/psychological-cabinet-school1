<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true)) {
    header('Allow: GET, POST, PUT, DELETE');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
if ($method !== 'GET') {
    psyspace_check_same_origin();
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);

    if ($method === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    } else {
        psyspace_require_csrf_header();
    }

    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');

    $input = $method === 'GET' ? [] : psyspace_read_json();
    $classId = filter_var(
        $method === 'GET' ? ($_GET['class_id'] ?? null) : ($input['class_id'] ?? null),
        FILTER_VALIDATE_INT
    );
    $sessionId = filter_var(
        $method === 'GET' ? ($_GET['session_id'] ?? null) : ($input['session_id'] ?? null),
        FILTER_VALIDATE_INT
    );

    if (!$classId || $classId < 1 || !$sessionId || $sessionId < 1) {
        psyspace_json(['ok' => false, 'error' => 'invalid_session'], 400);
    }

    psyspace_require_class_access($pdo, $user, (int)$classId);

    $sessionStmt = $pdo->prepare(
        'SELECT id, class_id FROM sociometry_sessions WHERE id = :session_id AND class_id = :class_id LIMIT 1'
    );
    $sessionStmt->execute([
        'session_id' => (int)$sessionId,
        'class_id' => (int)$classId,
    ]);
    if (!$sessionStmt->fetch()) {
        psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
    }

    if ($method === 'GET') {
        if (
            !psyspace_user_has_permission($pdo, $user, 'diagnostics.view')
            && !psyspace_user_has_permission($pdo, $user, 'diagnostics.manage')
        ) {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }

        $stmt = $pdo->prepare(
            'SELECT content, created_at, updated_at
             FROM sociometry_conclusions
             WHERE session_id = :session_id
             LIMIT 1'
        );
        $stmt->execute(['session_id' => (int)$sessionId]);
        $conclusion = $stmt->fetch() ?: null;
        psyspace_json(['ok' => true, 'conclusion' => $conclusion]);
    }

    $role = (string)($user['role'] ?? '');
    if ($method === 'POST' && !in_array($role, ['admin', 'psychologist'], true)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    if (in_array($method, ['PUT', 'DELETE'], true) && $role !== 'admin') {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }

    if ($method === 'DELETE') {
        $delete = $pdo->prepare(
            'DELETE FROM sociometry_conclusions WHERE session_id = :session_id'
        );
        $delete->execute(['session_id' => (int)$sessionId]);
        if ($delete->rowCount() !== 1) {
            psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
        }
        psyspace_audit($pdo, $user, 'sociometry.conclusion.delete', 'sociometry_session', (int)$sessionId);
        psyspace_json(['ok' => true, 'conclusion' => null]);
    }

    $content = trim((string)($input['content'] ?? ''));
    if ($content === '' || psyspace_text_length($content) > 30000) {
        psyspace_json(['ok' => false, 'error' => 'invalid_content'], 400);
    }

    if ($method === 'POST') {
        try {
            $insert = $pdo->prepare(
                'INSERT INTO sociometry_conclusions
                    (session_id, content, created_by, updated_by)
                 VALUES
                    (:session_id, :content, :created_by, :updated_by)'
            );
            $insert->execute([
                'session_id' => (int)$sessionId,
                'content' => $content,
                'created_by' => (int)$user['id'],
                'updated_by' => (int)$user['id'],
            ]);
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                psyspace_json(['ok' => false, 'error' => 'already_exists'], 409);
            }
            throw $e;
        }
        psyspace_audit($pdo, $user, 'sociometry.conclusion.create', 'sociometry_session', (int)$sessionId);
    } else {
        $exists = $pdo->prepare(
            'SELECT 1 FROM sociometry_conclusions WHERE session_id = :session_id LIMIT 1'
        );
        $exists->execute(['session_id' => (int)$sessionId]);
        if (!$exists->fetchColumn()) {
            psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
        }

        $update = $pdo->prepare(
            'UPDATE sociometry_conclusions
             SET content = :content, updated_by = :updated_by, updated_at = CURRENT_TIMESTAMP
             WHERE session_id = :session_id'
        );
        $update->execute([
            'content' => $content,
            'updated_by' => (int)$user['id'],
            'session_id' => (int)$sessionId,
        ]);
        psyspace_audit($pdo, $user, 'sociometry.conclusion.update', 'sociometry_session', (int)$sessionId);
    }

    $stmt = $pdo->prepare(
        'SELECT content, created_at, updated_at
         FROM sociometry_conclusions
         WHERE session_id = :session_id
         LIMIT 1'
    );
    $stmt->execute(['session_id' => (int)$sessionId]);
    psyspace_json(['ok' => true, 'conclusion' => $stmt->fetch() ?: null]);
} catch (Throwable $e) {
    error_log('[PsySpace] Sociometry conclusion failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
