<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';

try {
    psyspace_require_method('GET');
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (!in_array((string)($user['role'] ?? ''), ['admin', 'administrator', 'school_admin'], true)) {
        psyspace_json(['ok' => false, 'message' => 'Доступ разрешён только администратору.'], 403);
    }

    $all = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
    $cfg = is_array($all) && isset($all['max']) && is_array($all['max']) ? $all['max'] : [];
    $token = trim((string)($cfg['bot_token'] ?? ''));
    $secret = trim((string)($cfg['webhook_secret'] ?? ''));
    $configReady = !empty($cfg['enabled']) && $token !== '' && $secret !== ''
        && preg_match('/^[A-Za-z0-9_-]{5,256}$/', $secret) === 1;
    if (!$configReady) {
        psyspace_json([
            'ok' => true, 'config_ready' => false, 'subscription_found' => false,
            'message_callback' => false, 'bot_started' => false,
            'message' => 'Проверьте параметры MAX в config.php на сервере.'
        ]);
    }
    if (!function_exists('curl_init')) {
        psyspace_json(['ok' => false, 'message' => 'На сервере недоступно расширение cURL.'], 503);
    }

    $ch = curl_init('https://platform-api2.max.ru/subscriptions');
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($ch);
    $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = is_string($response) ? json_decode($response, true) : null;
    if (!is_array($decoded) || $httpStatus < 200 || $httpStatus >= 300
        || (isset($decoded['success']) && $decoded['success'] === false)) {
        error_log('[MAX] Webhook status check failed; HTTP ' . $httpStatus);
        psyspace_json([
            'ok' => false, 'http_status' => $httpStatus,
            'message' => 'MAX API не вернул список подписок. Проверьте токен бота и настройки MAX.'
        ], 502);
    }

    $subscriptions = $decoded['subscriptions'] ?? $decoded;
    if (!is_array($subscriptions)) $subscriptions = [];
    // The API may return a list directly or wrap it in "subscriptions".
    $found = false;
    $messageCallback = false;
    $botStarted = false;
    $expectedUrl = 'https://psysbor1.ru/psyspace/api/max-webhook.php';
    $walk = static function ($node) use (&$walk, &$found, &$messageCallback, &$botStarted, $expectedUrl): void {
        if (!is_array($node)) return;
        $url = (string)($node['url'] ?? '');
        if ($url === $expectedUrl) {
            $found = true;
            $types = $node['update_types'] ?? [];
            if (is_array($types)) {
                $messageCallback = $messageCallback || in_array('message_callback', $types, true);
                $botStarted = $botStarted || in_array('bot_started', $types, true);
            }
        }
        foreach ($node as $value) {
            if (is_array($value)) $walk($value);
        }
    };
    $walk($subscriptions);

    psyspace_json([
        'ok' => true,
        'config_ready' => true,
        'subscription_found' => $found,
        'message_callback' => $messageCallback,
        'bot_started' => $botStarted,
        'http_status' => $httpStatus,
    ]);
} catch (Throwable $e) {
    error_log('[MAX] Webhook status endpoint failed: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'message' => 'Внутренняя ошибка при проверке webhook.'], 500);
}
