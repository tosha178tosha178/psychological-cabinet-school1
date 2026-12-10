<?php
declare(strict_types=1);

// MAX webhook: no browser session or CSRF; authenticate using the subscription secret.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $cfg = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
    $maxCfg = is_array($cfg) && isset($cfg['max']) && is_array($cfg['max']) ? $cfg['max'] : [];
    $expected = (string)($maxCfg['webhook_secret'] ?? '');
    $provided = (string)($_SERVER['HTTP_X_MAX_BOT_API_SECRET'] ?? '');
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        http_response_code(401);
        echo json_encode(['ok' => false]);
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['ok' => false]);
        exit;
    }
    $raw = file_get_contents('php://input');
    $update = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($update)) {
        http_response_code(400);
        echo json_encode(['ok' => false]);
        exit;
    }

    // Acknowledge quickly; process only the one-time account-link event.
    http_response_code(200);
    echo json_encode(['ok' => true]);
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

    $type = (string)($update['update_type'] ?? $update['type'] ?? '');
    if ($type !== 'bot_started') exit;
    $payload = trim((string)($update['payload'] ?? ''));
    $maxUserId = filter_var($update['user']['user_id'] ?? null, FILTER_VALIDATE_INT);
    if ($payload === '' || !$maxUserId || $maxUserId < 1 || strlen($payload) > 128) exit;

    require_once __DIR__ . '/db.php';
    $pdo = psyspace_db();
    $hash = hash('sha256', $payload);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, user_id FROM psyspace_max_link_codes
             WHERE code_hash = :code_hash AND consumed_at IS NULL AND expires_at > NOW()
             LIMIT 1 FOR UPDATE'
        );
        $stmt->execute(['code_hash' => $hash]);
        $code = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$code) {
            $pdo->rollBack();
            exit;
        }
        $pdo->prepare('DELETE FROM psyspace_max_links WHERE max_user_id = :max_user_id')
            ->execute(['max_user_id' => (int)$maxUserId]);
        $pdo->prepare(
            'INSERT INTO psyspace_max_links (user_id, max_user_id, linked_at)
             VALUES (:user_id, :max_user_id, NOW())
             ON DUPLICATE KEY UPDATE max_user_id = VALUES(max_user_id), linked_at = NOW()'
        )->execute(['user_id' => (int)$code['user_id'], 'max_user_id' => (int)$maxUserId]);
        $pdo->prepare('UPDATE psyspace_max_link_codes SET consumed_at = NOW() WHERE id = :id')
            ->execute(['id' => (int)$code['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[MAX] Webhook account-link processing failed.');
    }
} catch (Throwable $e) {
    error_log('[MAX] Webhook rejected due to internal error.');
    if (!headers_sent()) http_response_code(500);
    echo json_encode(['ok' => false]);
}
