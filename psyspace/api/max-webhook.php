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

    // MAX callback: acknowledge the button press in MAX and notify the class teacher.
    if ($type === 'message_callback') {
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/max-lib.php';
        $callback = is_array($update['callback'] ?? null) ? $update['callback'] : [];
        $callbackPayload = trim((string)($callback['payload'] ?? ''));
        $callbackId = trim((string)($callback['callback_id'] ?? ''));
        $maxUserId = filter_var($callback['user']['user_id'] ?? null, FILTER_VALIDATE_INT);

        if ($callbackId === '') {
            error_log('[MAX emergency] Callback received without callback_id.');
            exit;
        }

        try {
            if (!preg_match('/^ea_accept:([1-9][0-9]*):([a-f0-9]{48})$/', $callbackPayload, $match)
                || !$maxUserId || $maxUserId < 1) {
                psyspace_max_answer_callback($callbackId, '⛔ Не удалось подтвердить экстренный сигнал: данные кнопки некорректны. Откройте кабинет и свяжитесь с инициатором.', 'Не удалось подтвердить сигнал.');
                exit;
            }

            $pdo = psyspace_db();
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
                // Inform all other MAX-linked specialists that this signal is already accepted.
                $acceptedByStmt = $pdo->prepare('SELECT full_name FROM users WHERE id=:id LIMIT 1');
                $acceptedByStmt->execute(['id'=>(int)$staff['id']]);
                $acceptedByName = trim((string)($acceptedByStmt->fetchColumn() ?: ''));
                if ($acceptedByName === '') $acceptedByName = 'Психологическая служба';

                $alertInfoStmt = $pdo->prepare('SELECT class_name FROM emergency_assistance_alerts WHERE id=:id LIMIT 1');
                $alertInfoStmt->execute(['id'=>$alertId]);
                $acceptedClassName = (string)($alertInfoStmt->fetchColumn() ?: 'неизвестный класс');

                $otherRecipientsStmt = $pdo->prepare(
                    "SELECT DISTINCT m.max_user_id
                     FROM psyspace_max_links m
                     INNER JOIN users u ON u.id=m.user_id
                     WHERE u.is_active=1
                       AND u.role IN ('admin','administrator','school_admin','psychologist')
                       AND m.max_user_id IS NOT NULL
                       AND u.id<>:accepted_by"
                );
                $otherRecipientsStmt->execute(['accepted_by'=>(int)$staff['id']]);
                $otherRecipients = $otherRecipientsStmt->fetchAll(PDO::FETCH_COLUMN);
                $teamMessage = "✅ ИНФОРМАЦИЯ ПО ЭКСТРЕННОМУ СИГНАЛУ ПРИНЯТА\\n\\n"
                    . "Класс: ".$acceptedClassName."\\n"
                    . "Заявка №".$alertId."\\n"
                    . "Принял информацию: ".$acceptedByName."\\n\\n"
                    . "Повторно реагировать на этот сигнал не требуется.";
                foreach ($otherRecipients as $otherMaxUserId) {
                    psyspace_max_send_user_message((int)$otherMaxUserId, $teamMessage);
                }

                $teacherStmt = $pdo->prepare(
                    "SELECT a.class_name,u.full_name,m.max_user_id
                     FROM emergency_assistance_alerts a
                     INNER JOIN users u ON u.id=a.teacher_id
                     LEFT JOIN psyspace_max_links m ON m.user_id=u.id
                     WHERE a.id=:id LIMIT 1"
                );
                $teacherStmt->execute(['id'=>$alertId]);
                $teacher = $teacherStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $className = (string)($teacher['class_name'] ?? 'неизвестный класс');
                $teacherMessage = "✅ ПСИХОЛОГИЧЕСКАЯ СЛУЖБА ПРИНЯЛА ЭКСТРЕННЫЙ СИГНАЛ\n\n"
                    . "Класс: ".$className."\n"
                    . "Специалист подтвердил получение сигнала в MAX и направляется к классу. Оставайтесь рядом с ребёнком и следуйте инструкциям в кабинете.";
                $teacherNotified = !empty($teacher['max_user_id'])
                    ? psyspace_max_send_user_message((int)$teacher['max_user_id'], $teacherMessage)
                    : false;

                psyspace_max_answer_callback(
                    $callbackId,
                    "✅ ИНФОРМАЦИЯ ПРИНЯТА\n\nКласс: ".$className."\nПсихологическая служба подтвердила получение экстренного сигнала."
                        . ($teacherNotified ? "\nКлассному руководителю отправлено сообщение в MAX." : "\nНе удалось отправить отдельное сообщение классному руководителю в MAX; статус заявки сохранён в кабинете."),
                    'Подтверждение принято.'
                );
            } else {
                $check = $pdo->prepare(
                    'SELECT a.status,u.full_name AS accepted_by_name
                     FROM emergency_assistance_alerts a
                     LEFT JOIN users u ON u.id=a.accepted_by
                     WHERE a.id=:id LIMIT 1'
                );
                $check->execute(['id'=>$alertId]);
                $current = $check->fetch(PDO::FETCH_ASSOC) ?: [];
                $currentStatus = (string)($current['status'] ?? '');
                if ($currentStatus === 'accepted') {
                    $acceptedByName = trim((string)($current['accepted_by_name'] ?? ''));
                    if ($acceptedByName === '') $acceptedByName = 'другой специалист';
                    psyspace_max_answer_callback(
                        $callbackId,
                        "ℹ️ ЭТОТ ЭКСТРЕННЫЙ СИГНАЛ УЖЕ ПРИНЯТ\\n\\nИнформацию принял: ".$acceptedByName."\\nПовторно реагировать на этот сигнал не требуется.",
                        'Сигнал уже принят.'
                    );
                } else {
                    psyspace_max_answer_callback($callbackId, '⛔ Не удалось подтвердить сигнал: заявка не найдена или кнопка устарела. Проверьте актуальную заявку в кабинете и свяжитесь с классным руководителем.', 'Не удалось подтвердить сигнал.');
                    error_log('[MAX emergency] Callback did not match a pending alert. Alert ID: '.$alertId);
                }
            }
        } catch (Throwable $e) {
            error_log('[MAX emergency] Callback processing failed: '.$e->getMessage());
            psyspace_max_answer_callback($callbackId, '⛔ Не удалось подтвердить экстренный сигнал из-за ошибки сервера. Свяжитесь с классным руководителем напрямую и повторите проверку в кабинете.', 'Ошибка подтверждения.');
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
