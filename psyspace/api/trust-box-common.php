<?php
declare(strict_types=1);

/**
 * Общие функции анонимного «Ящика доверия».
 * Этот файл подключается только серверными API.
 */
require_once __DIR__ . '/_init.php';

function trust_box_secret(): string
{
    static $key = null;
    if (is_string($key)) return $key;

    $configPath = __DIR__ . '/config.php';
    $config = is_file($configPath) ? require $configPath : null;
    $seed = is_array($config) ? (string)($config['trust_box_secret'] ?? $config['setup_key'] ?? '') : '';
    if (strlen($seed) < 32 || str_contains($seed, 'ВПИШИТЕ_')) {
        throw new RuntimeException('Trust Box secret is not configured.');
    }

    $key = hash_hmac('sha256', 'psyspace-trust-box-v1', $seed, true);
    return $key;
}

function trust_box_encrypt(string $plain): string
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('OpenSSL is required for Trust Box encryption.');
    }
    $nonce = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', trust_box_secret(), OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if (!is_string($cipher) || strlen($tag) !== 16) {
        throw new RuntimeException('Trust Box encryption failed.');
    }
    return base64_encode($nonce . $tag . $cipher);
}

function trust_box_decrypt(string $encoded): string
{
    $raw = base64_decode($encoded, true);
    if (!is_string($raw) || strlen($raw) < 29) {
        throw new RuntimeException('Trust Box encrypted message is invalid.');
    }
    $nonce = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', trust_box_secret(), OPENSSL_RAW_DATA, $nonce, $tag, '');
    if (!is_string($plain)) {
        throw new RuntimeException('Trust Box message could not be decrypted.');
    }
    return $plain;
}

function trust_box_device_token(): string
{
    $name = 'PSYSPACE_TRUST_DEVICE';
    $token = (string)($_COOKIE[$name] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]{40,60}$/', $token)) {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        setcookie($name, $token, [
            'expires' => time() + 31536000,
            'path' => '/psyspace/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[$name] = $token;
    }
    return $token;
}

function trust_box_device_hash(): string
{
    return hash_hmac('sha256', trust_box_device_token(), trust_box_secret());
}

function trust_box_token_hash(string $token): string
{
    return hash('sha256', $token);
}

function trust_box_ip_burst(PDO $pdo): bool
{
    // IP не сохраняется в открытом виде. В таблицу попадает только HMAC-хеш,
    // который нужен для короткого анализа массовых отправок и удаляется через 24 часа.
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($ip === '') return false;

    $ipHash = hash_hmac('sha256', $ip, trust_box_secret());
    $windowStart = (int)(floor(time() / 120) * 120);
    $start = gmdate('Y-m-d H:i:s', $windowStart);
    $expires = gmdate('Y-m-d H:i:s', $windowStart + 86400);

    $pdo->exec("DELETE FROM trust_box_ip_activity WHERE expires_at < UTC_TIMESTAMP()");
    $stmt = $pdo->prepare(
        'INSERT INTO trust_box_ip_activity (ip_hash, window_start, request_count, expires_at)
         VALUES (:ip_hash, :window_start, 1, :expires_at)
         ON DUPLICATE KEY UPDATE request_count = request_count + 1, expires_at = VALUES(expires_at)'
    );
    $stmt->execute(['ip_hash' => $ipHash, 'window_start' => $start, 'expires_at' => $expires]);
    $countStmt = $pdo->prepare(
        'SELECT request_count FROM trust_box_ip_activity WHERE ip_hash = :ip_hash AND window_start = :window_start LIMIT 1'
    );
    $countStmt->execute(['ip_hash' => $ipHash, 'window_start' => $start]);
    return (int)$countStmt->fetchColumn() >= 8;
}

function trust_box_public_chat_url(string $token): string
{
    return '/psyspace/trust-chat.html#' . rawurlencode($token);
}

function trust_box_find_active_for_device(PDO $pdo): ?array
{
    $stmt = $pdo->prepare(
        "SELECT id, topic, token_cipher, created_at
         FROM trust_box_chats
         WHERE device_hash = :device_hash AND status = 'open'
         LIMIT 1"
    );
    $stmt->execute(['device_hash' => trust_box_device_hash()]);
    $chat = $stmt->fetch();
    return $chat ?: null;
}

/**
 * Создаёт нейтральное внутреннее уведомление и отправляет MAX-сигнал
 * всем активным психологам и администраторам, привязавшим MAX.
 * Текст обращения и переписка никогда не передаются в уведомления.
 */
function trust_box_notify_staff(PDO $pdo, int $chatId, string $kind): void
{
    try {
        require_once __DIR__ . '/notifications-lib.php';
        require_once __DIR__ . '/max-lib.php';
        $recipients = psyspace_notification_staff_ids($pdo);
        if (!$recipients) return;

        $title = $kind === 'new_chat'
            ? 'Новое обращение в Ящик доверия'
            : 'Новое сообщение в Ящике доверия';
        $message = 'Обращение №' . $chatId . '. Откройте раздел «Ящик доверия» в кабинете.';
        psyspace_notification_store(
            $pdo,
            ['id' => 0],
            $kind === 'new_chat' ? 'trust_box_new_chat' : 'trust_box_new_message',
            $title,
            $message,
            'trust',
            $chatId,
            $recipients
        );

        $marks = implode(',', array_fill(0, count($recipients), '?'));
        $stmt = $pdo->prepare(
            "SELECT DISTINCT max_user_id FROM psyspace_max_links
             WHERE user_id IN ($marks) AND max_user_id IS NOT NULL AND max_user_id > 0"
        );
        $stmt->execute($recipients);
        $maxIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $maxMessage = "Психологический кабинет МБОУ «СОШ № 1»\n"
            . $title . "\n"
            . 'Обращение №' . $chatId . ".\n"
            . 'Откройте кабинет → Ящик доверия.';
        foreach ($maxIds as $maxId) {
            psyspace_max_send_user_message($maxId, $maxMessage);
        }
    } catch (Throwable $e) {
        // Уведомления не должны отменять сохранение анонимного обращения.
        error_log('[Trust Box] Staff notification failed: ' . $e->getMessage());
    }
}

function trust_box_require_staff(PDO $pdo): array
{
    $user = psyspace_require_auth($pdo);
    if (!in_array((string)($user['role'] ?? ''), ['admin', 'psychologist'], true)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    return $user;
}
