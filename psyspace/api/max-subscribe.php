<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (!in_array((string)($user['role'] ?? ''), ['admin', 'administrator', 'school_admin'], true)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    psyspace_require_method('POST');
    psyspace_check_same_origin();
    psyspace_require_csrf_header();

    $all = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
    $cfg = is_array($all) && isset($all['max']) && is_array($all['max']) ? $all['max'] : [];
    $token = trim((string)($cfg['bot_token'] ?? ''));
    $secret = trim((string)($cfg['webhook_secret'] ?? ''));
    if (empty($cfg['enabled']) || $token === '' || $secret === '' || !preg_match('/^[A-Za-z0-9_-]{5,256}$/', $secret)) {
        psyspace_json(['ok' => false, 'error' => 'max_config_incomplete'], 400);
    }
    if (!function_exists('curl_init')) psyspace_json(['ok' => false, 'error' => 'curl_unavailable'], 503);

    $body = json_encode([
        'url' => 'https://psysbor1.ru/psyspace/api/max-webhook.php',
        'update_types' => ['bot_started', 'message_callback'],
        'secret' => $secret,
    ], JSON_UNESCAPED_SLASHES);
    $ch = curl_init('https://platform-api2.max.ru/subscriptions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = is_string($response) ? json_decode($response, true) : null;
    if ($response === false || $status < 200 || $status >= 300 || (is_array($decoded) && array_key_exists('success', $decoded) && !$decoded['success'])) {
        error_log('[MAX] Webhook subscription request failed; HTTP ' . $status);
        psyspace_json(['ok' => false, 'error' => 'max_subscription_failed', 'http_status' => $status], 502);
    }
    psyspace_json(['ok' => true, 'message' => 'webhook_subscribed']);
} catch (Throwable $e) {
    error_log('[MAX] Webhook subscription endpoint failed.');
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
