<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $cfg = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
    $maxCfg = is_array($cfg) && isset($cfg['max']) && is_array($cfg['max']) ? $cfg['max'] : [];
    $botUsername = trim((string)($maxCfg['bot_username'] ?? 'se1000002106_bot'));
    if (!preg_match('/^[A-Za-z0-9_]{3,64}$/', $botUsername)) {
        psyspace_json(['ok' => false, 'error' => 'max_not_configured'], 503);
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        $stmt = $pdo->prepare('SELECT linked_at FROM psyspace_max_links WHERE user_id = :user_id LIMIT 1');
        $stmt->execute(['user_id' => (int)$user['id']]);
        $linkedAt = $stmt->fetchColumn();
        psyspace_json(['ok' => true, 'linked' => (bool)$linkedAt, 'linked_at' => $linkedAt ?: null]);
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }

    psyspace_check_same_origin();
    psyspace_require_csrf_header();
    $action = (string)($_POST['action'] ?? 'create');

    if ($action === 'unlink') {
        $stmt = $pdo->prepare('DELETE FROM psyspace_max_links WHERE user_id = :user_id');
        $stmt->execute(['user_id' => (int)$user['id']]);
        psyspace_json(['ok' => true, 'linked' => false]);
    }
    if ($action !== 'create') psyspace_json(['ok' => false, 'error' => 'invalid_action'], 400);

    $code = bin2hex(random_bytes(24));
    $hash = hash('sha256', $code);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM psyspace_max_link_codes WHERE user_id = :user_id OR expires_at < NOW()')
            ->execute(['user_id' => (int)$user['id']]);
        $stmt = $pdo->prepare(
            'INSERT INTO psyspace_max_link_codes (user_id, code_hash, expires_at)
             VALUES (:user_id, :code_hash, DATE_ADD(NOW(), INTERVAL 10 MINUTE))'
        );
        $stmt->execute(['user_id' => (int)$user['id'], 'code_hash' => $hash]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $link = 'https://max.ru/' . $botUsername . '?start=' . rawurlencode($code);
    psyspace_json(['ok' => true, 'link' => $link, 'expires_in' => 600]);
} catch (Throwable $e) {
    error_log('[MAX] Link endpoint failed: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
