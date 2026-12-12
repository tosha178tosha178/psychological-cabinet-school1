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

    // MAX callback: only a linked active psychologist/admin may acknowledge an alert.
    if ($type === 'message_callback') {
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/max-lib.php';
        $pdo = psyspace_db();
        $callback = is_array($update['callback'] ?? null) ? $update['callback'] : [];
        $callbackPayload = trim((string)($callback['payload'] ?? ''));
        $callbackId = trim((string)($callback['callback_id'] ?? ''));
        $maxUserId = filter_var($callback['user']['user_id'] ?? null, FILTER_VALIDATE_INT);
        if (!preg_match('/^ea_accept:([1-9][0-9]*):([a-f0-9]{48})$/', $callbackPayload, $match)
            || !$maxUserId || $maxUserId < 1 || $callbackId === '') exit;

        $staffStmt = $pdo->prepare(
            "SELECT u.id,u.role FROM psyspace_max_links m
             INNER JOIN users u ON u.id=m.user_id
             WHERE m.max_user_id=:max_user_id AND u.is_active=1
               AND u.role IN ('admin','administrator','school_admin','psychologist')
             LIMIT 1"
        );
        $staffStmt->execute(['max_user_id'=>(int)$maxUserId]);
        $staff = $staffStmt->fetch(PDO::FETCH_ASSOC);
        if (!$staff) {
            psyspace_max_answer_callback($callbackId, '⛔ Подтвердить экстренный вызов могут только психолог или администратор.', 'Недостаточно прав.');
            exit;
        }

        $alertId = (int)$match[1];
        $tokenHash = hash('sha256', $match[2]);
        $accept = $pdo->prepare(
            "UPDATE emergency_assistance_alerts
             SET status='accepted',accepted_by=:accepted_by,accepted_at=NOW()
             WHERE id=:id AND status='pending' AND accept_token_hash=:token_hash"
        );
        $accept->execute(['accepted_by'=>(int)$staff['id'],'id'=>$alertId,'token_hash'=>$tokenHash]);
        if ($accept->rowCount() === 1) {
            $classStmt = $pdo->prepare('SELECT class_name FROM emergency_assistance_alerts WHERE id=:id LIMIT 1');
            $classStmt->execute(['id'=>$alertId]);
            $className = (string)($classStmt->fetchColumn() ?: 'неизвестный класс');
            psyspace_max_answer_callback(
                $callbackId,
                "✅ ИНФОРМАЦИЯ ПРИНЯТА\n\nКласс: ".$className."\nПсихологическая служба подтвердила получение экстренного сигнала. Классному руководителю отправлен статус «Психологическая служба уже в пути».",
                'Подтверждение принято.'
            );
        } else {
            psyspace_max_answer_callback($callbackId, 'ℹ️ Этот сигнал уже был подтверждён или ссылка подтверждения недействительна.', 'Сигнал уже обработан.');
        }
        exit;
    }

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
