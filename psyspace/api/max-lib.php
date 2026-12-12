<?php
declare(strict_types=1);

/** Серверная интеграция с MAX. Токен читается только из config.php. */
function psyspace_max_config(): array {
    static $config = null;
    if (is_array($config)) return $config;
    $path = __DIR__ . '/config.php';
    if (!is_file($path) || !is_readable($path)) return $config = [];
    $all = require $path;
    return $config = (is_array($all) && isset($all['max']) && is_array($all['max'])) ? $all['max'] : [];
}

function psyspace_max_send_user_message(int $maxUserId, string $message): bool {
    $cfg = psyspace_max_config();
    $token = trim((string)($cfg['bot_token'] ?? ''));
    if (empty($cfg['enabled']) || $token === '' || $maxUserId < 1 || !function_exists('curl_init')) return false;

    $url = 'https://platform-api2.max.ru/messages?user_id=' . rawurlencode((string)$maxUserId);
    $payload = json_encode(['text' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) return false;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($response === false || $status < 200 || $status >= 300) {
        $responseText = is_string($response) ? substr(preg_replace('/[\\r\\n\\t]+/', ' ', $response), 0, 1000) : '';
        error_log('[MAX] Message delivery failed; recipient=' . $maxUserId . '; HTTP ' . $status
            . ($error !== '' ? '; transport error=' . substr($error, 0, 300) : '')
            . ($responseText !== '' ? '; response=' . $responseText : ''));
        return false;
    }
    return true;
}

/** Уведомляет назначенного специалиста о новой заявке; не мешает её сохранению. */
function psyspace_max_notify_consultation_request(PDO $pdo, int $consultationId): void {
    try {
        $stmt = $pdo->prepare(
            "SELECT c.provider_id, c.desired_datetime, c.consultation_mode,
                    cl.name AS class_name, requester.full_name AS requester_name,
                    m.max_user_id
             FROM consultations c
             INNER JOIN classes cl ON cl.id = c.class_id
             INNER JOIN users requester ON requester.id = c.requester_id
             LEFT JOIN psyspace_max_links m ON m.user_id = c.provider_id
             WHERE c.id = :id LIMIT 1"
        );
        $stmt->execute(['id' => $consultationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['max_user_id'])) return;

        $timestamp = strtotime((string)$row['desired_datetime']);
        if ($timestamp === false) return;
        $mode = ($row['consultation_mode'] ?? '') === 'online' ? 'Онлайн' : 'Очно';
        $message = "Новая заявка на консультацию в психологический кабинет.\n"
            . 'Класс: ' . (string)$row['class_name'] . "\n"
            . 'Заявитель: ' . (string)$row['requester_name'] . "\n"
            . 'Желаемая дата: ' . date('d.m.Y', $timestamp) . ' в ' . date('H:i', $timestamp) . "\n"
            . 'Формат: ' . $mode . "\n"
            . 'Откройте кабинет, чтобы просмотреть заявку и принять решение.';
        psyspace_max_send_user_message((int)$row['max_user_id'], $message);
    } catch (Throwable $e) {
        // Ошибка MAX не должна мешать регистрации заявки или штатным уведомлениям.
        error_log('[MAX] New consultation request notification skipped due to internal error.');
    }
}

/** Отправляет подтверждение только инициатору заявки; не мешает сохранению консультации. */
function psyspace_max_notify_consultation_confirmed(PDO $pdo, int $consultationId): void {
    try {
        $stmt = $pdo->prepare(
            "SELECT c.requester_id, c.desired_datetime, c.consultation_mode, c.meeting_url,
                    cl.name AS class_name, p.full_name AS provider_name, m.max_user_id
             FROM consultations c
             INNER JOIN classes cl ON cl.id = c.class_id
             LEFT JOIN users p ON p.id = c.provider_id
             LEFT JOIN psyspace_max_links m ON m.user_id = c.requester_id
             WHERE c.id = :id LIMIT 1"
        );
        $stmt->execute(['id' => $consultationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['max_user_id'])) return;

        $date = date('d.m.Y', strtotime((string)$row['desired_datetime']));
        $time = date('H:i', strtotime((string)$row['desired_datetime']));
        $mode = ($row['consultation_mode'] ?? '') === 'online' ? 'Онлайн' : 'Очно';
        $message = "Ваша заявка на консультацию подтверждена.\n"
            . 'Класс: ' . (string)$row['class_name'] . "\n"
            . 'Дата: ' . $date . ' в ' . $time . "\n"
            . 'Формат: ' . $mode . "\n"
            . 'Специалист: ' . (string)($row['provider_name'] ?: 'психолог');
        if ($mode === 'Онлайн' && !empty($row['meeting_url'])) {
            $message .= "\nСсылка на встречу в MAX: " . (string)$row['meeting_url'];
        }
        psyspace_max_send_user_message((int)$row['max_user_id'], $message);
    } catch (Throwable $e) {
        // Ошибка MAX не должна отменять уже подтверждённую консультацию.
        error_log('[MAX] Consultation notification skipped due to internal error.');
    }
}

/** Отправляет экстренное оповещение с подтверждением получения через inline callback. */
function psyspace_max_send_emergency_alert(int $maxUserId, string $message, string $callbackPayload): bool {
    $cfg = psyspace_max_config();
    $token = trim((string)($cfg['bot_token'] ?? ''));
    if (empty($cfg['enabled']) || $token === '' || $maxUserId < 1 || !function_exists('curl_init')) return false;
    $url = 'https://platform-api2.max.ru/messages?user_id=' . rawurlencode((string)$maxUserId);
    $payload = json_encode([
        'text' => $message,
        'attachments' => [[
            'type' => 'inline_keyboard',
            'payload' => ['buttons' => [[[
                'type' => 'callback',
                'text' => 'Принял информацию',
                'payload' => $callbackPayload
            ]]]]
        ]]
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) return false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($response === false || $status < 200 || $status >= 300) {
        error_log('[MAX] Emergency alert delivery failed; HTTP ' . $status . ($error !== '' ? '; transport error' : ''));
        return false;
    }
    return true;
}

/** Отправляет заявку на тестирование с решениями в MAX. */
function psyspace_max_send_testing_request(int $maxUserId, string $message, int $requestId, string $token): bool {
    $cfg = psyspace_max_config();
    $apiToken = trim((string)($cfg['bot_token'] ?? ''));
    if (empty($cfg['enabled']) || $apiToken === '' || $maxUserId < 1 || !function_exists('curl_init')) return false;
    $buttons = [[
        ['type' => 'callback', 'text' => 'Одобрить', 'payload' => 'tr_accept:' . $requestId . ':' . $token],
        ['type' => 'callback', 'text' => 'Отклонить', 'payload' => 'tr_reject:' . $requestId . ':' . $token]
    ]];
    $payload = json_encode([
        'text' => $message,
        'attachments' => [['type' => 'inline_keyboard', 'payload' => ['buttons' => $buttons]]]
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) return false;
    $ch = curl_init('https://platform-api2.max.ru/messages?user_id=' . rawurlencode((string)$maxUserId));
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $apiToken, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($response === false || $status < 200 || $status >= 300) {
        error_log('[MAX] Testing request delivery failed; HTTP ' . $status . ($error !== '' ? '; transport error' : ''));
        return false;
    }
    return true;
}

/** Обновляет исходное сообщение MAX после нажатия callback-кнопки. */
function psyspace_max_answer_callback(string $callbackId, string $message, string $notification = ''): bool {
    $cfg = psyspace_max_config();
    $token = trim((string)($cfg['bot_token'] ?? ''));
    if ($token === '' || $callbackId === '' || !function_exists('curl_init')) return false;
    $url = 'https://platform-api2.max.ru/answers?callback_id=' . rawurlencode($callbackId);
    $payload = json_encode([
        'message' => ['text' => $message],
        'notification' => $notification !== '' ? $notification : null
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) return false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $token, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $response !== false && $status >= 200 && $status < 300;
}
