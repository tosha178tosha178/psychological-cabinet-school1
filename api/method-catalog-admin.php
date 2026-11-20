<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/method-definitions.php';
require_once __DIR__ . '/method-catalog.php';

try {
    $pdo = psyspace_db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'PATCH'], true)) {
        header('Allow: GET, PATCH');
        psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
    if ($method !== 'GET') psyspace_check_same_origin();

    $user = psyspace_require_auth($pdo);
    if ($method === 'GET') {
        if (!psyspace_user_has_permission($pdo, $user, 'diagnostics.view')
            && !psyspace_user_has_permission($pdo, $user, 'diagnostics.manage')) {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $stmt = $pdo->query('SELECT method_key FROM method_catalog_visibility WHERE is_visible = 0 ORDER BY method_key');
        psyspace_json(['ok' => true, 'hidden_methods' => array_values($stmt->fetchAll(PDO::FETCH_COLUMN))]);
    }

    if (!psyspace_is_admin($user)) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $key = trim((string)($input['method_key'] ?? ''));
    $action = (string)($input['action'] ?? '');
    if (!in_array($key, psyspace_method_catalog_keys(), true) || !in_array($action, ['hide', 'restore'], true)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }

    $visible = $action === 'restore' ? 1 : 0;
    $stmt = $pdo->prepare(
        'INSERT INTO method_catalog_visibility (method_key, is_visible, updated_by)
         VALUES (:method_key, :is_visible, :updated_by)
         ON DUPLICATE KEY UPDATE
           is_visible = VALUES(is_visible),
           updated_by = VALUES(updated_by),
           updated_at = CURRENT_TIMESTAMP'
    );
    $stmt->execute([
        'method_key' => $key,
        'is_visible' => $visible,
        'updated_by' => (int)$user['id'],
    ]);
    psyspace_audit($pdo, $user, 'method_catalog.' . $action, 'method_catalog', null);
    psyspace_json(['ok' => true, 'method_key' => $key, 'is_visible' => (bool)$visible]);
} catch (Throwable $e) {
    error_log('[PsySpace] Method catalog administration failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
