<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/method-definitions.php';
require_once __DIR__ . '/method-catalog.php';

try {
    $pdo = psyspace_db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'PUT'], true)) {
        header('Allow: GET, PUT');
        psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
    if ($method === 'PUT') psyspace_check_same_origin();
    $user = psyspace_require_auth($pdo);

    if ($method === 'GET') {
        psyspace_require_permission($pdo, $user, 'diagnostics.manage');
        $stmt = $pdo->query('SELECT methods_json FROM front_test_method_sets WHERE id=1 LIMIT 1');
        $raw = $stmt->fetchColumn();
        $methods = is_string($raw) ? json_decode($raw, true) : [];
        if (!is_array($methods)) $methods = [];
        $valid = [];
        foreach ($methods as $key) {
            $key = (string)$key;
            if (($key === 'sociometry' || psyspace_method_definition($pdo, $key)) && psyspace_method_catalog_is_visible($pdo, $key)) $valid[] = $key;
        }
        psyspace_json(['ok' => true, 'methods' => array_values(array_unique($valid))]);
    }

    if (!psyspace_is_admin($user)) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $methods = $input['methods'] ?? null;
    if (!is_array($methods) || count($methods) > 100) psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    $keys = array_values(array_unique(array_map('strval', $methods)));
    if (count($keys) !== count($methods)) psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    foreach ($keys as $key) {
        if ($key !== 'sociometry' && !psyspace_method_definition($pdo, $key)) psyspace_json(['ok' => false, 'error' => 'method_unavailable'], 400);
        psyspace_require_method_catalog_visible($pdo, $key);
    }
    $json = json_encode($keys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $stmt = $pdo->prepare('INSERT INTO front_test_method_sets (id, methods_json, updated_by) VALUES (1, :methods, :user_id) ON DUPLICATE KEY UPDATE methods_json=VALUES(methods_json), updated_by=VALUES(updated_by), updated_at=CURRENT_TIMESTAMP');
    $stmt->execute(['methods' => $json, 'user_id' => (int)$user['id']]);
    psyspace_audit($pdo, $user, 'front_test.method_set.update', 'front_test_method_set', 1);
    psyspace_json(['ok' => true, 'methods' => $keys]);
} catch (Throwable $e) {
    error_log('[PsySpace] Front test method set failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
