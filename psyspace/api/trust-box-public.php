<?php
declare(strict_types=1);
require_once __DIR__ . '/trust-box-common.php';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');

try {
    $pdo = psyspace_db();
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? '');

    if ($method === 'GET') {
        $action = (string)($_GET['action'] ?? 'bootstrap');
        if ($action !== 'bootstrap') {
            psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
        }
        // Очистка истёкших хешей IP выполняется при каждом открытии формы.
        $pdo->exec("DELETE FROM trust_box_ip_activity WHERE expires_at < UTC_TIMESTAMP()");
        $active = trust_box_find_active_for_device($pdo);
        $activeUrl = null;
        if ($active && !empty($active['token_cipher'])) {
            $token = trust_box_decrypt((string)$active['token_cipher']);
            $activeUrl = trust_box_public_chat_url($token);
        }
        psyspace_json([
            'ok' => true,
            'has_active_chat' => $active !== null,
            'active_chat_url' => $activeUrl,
        ]);
    }

    psyspace_require_method('POST');
    psyspace_check_same_origin();
    $input = psyspace_read_json();
    $action = (string)($input['action'] ?? '');

    if ($action === 'create') {
        // Скрытое поле-ловушка для простых ботов. Для настоящего посетителя оно пустое.
        if (trim((string)($input['website'] ?? '')) !== '') {
            psyspace_json(['ok' => true, 'created' => true]);
        }

        $topics = [
            'bullying' => 'Буллинг и травля',
            'conflict' => 'Конфликты с одноклассниками',
            'teacher' => 'Проблемы с учителями',
            'emotional' => 'Тревога и эмоциональные трудности',
            'family' => 'Семейные проблемы',
            'safety' => 'Безопасность и угроза',
            'other' => 'Другое',
        ];
        $topicCode = (string)($input['topic'] ?? 'other');
        $message = trim((string)($input['message'] ?? ''));
        $secretWord = trim((string)($input['secret_word'] ?? ''));
        $secretWord = function_exists('mb_strtolower') ? mb_strtolower($secretWord, 'UTF-8') : strtolower($secretWord);
        $length = function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message);
        $secretLength = function_exists('mb_strlen') ? mb_strlen($secretWord, 'UTF-8') : strlen($secretWord);
        if (!isset($topics[$topicCode]) || $length < 5 || $length > 5000 || $secretLength < 3 || $secretLength > 100 || strlen($secretWord) > 72) {
            psyspace_json(['ok' => false, 'error' => 'invalid_input'], 422);
        }

        $deviceHash = trust_box_device_hash();
        $active = trust_box_find_active_for_device($pdo);
        if ($active) {
            $token = trust_box_decrypt((string)$active['token_cipher']);
            psyspace_json([
                'ok' => true,
                'already_active' => true,
                'chat_url' => trust_box_public_chat_url($token),
            ]);
        }

        $riskFlag = trust_box_ip_burst($pdo) ? 1 : 0;
        $token = bin2hex(random_bytes(32));
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO trust_box_chats
                    (topic, status, device_hash, token_hash, token_cipher, secret_hash, risk_flag, saved, content_deleted, created_at, updated_at)
                 VALUES
                    (:topic, 'open', :device_hash, :token_hash, :token_cipher, :secret_hash, :risk_flag, 0, 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $stmt->execute([
                'topic' => $topics[$topicCode],
                'device_hash' => $deviceHash,
                'token_hash' => trust_box_token_hash($token),
                'token_cipher' => trust_box_encrypt($token),
                'secret_hash' => password_hash($secretWord, PASSWORD_DEFAULT),
                'risk_flag' => $riskFlag,
            ]);
            $chatId = (int)$pdo->lastInsertId();
            $messageStmt = $pdo->prepare(
                "INSERT INTO trust_box_messages (chat_id, sender, user_id, message_cipher, created_at)
                 VALUES (:chat_id, 'student', NULL, :message_cipher, UTC_TIMESTAMP())"
            );
            $messageStmt->execute(['chat_id' => $chatId, 'message_cipher' => trust_box_encrypt($message)]);
            $pdo->commit();
            trust_box_notify_staff($pdo, $chatId, 'new_chat');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
                $active = trust_box_find_active_for_device($pdo);
                if ($active && !empty($active['token_cipher'])) {
                    $existingToken = trust_box_decrypt((string)$active['token_cipher']);
                    psyspace_json(['ok' => true, 'already_active' => true, 'chat_url' => trust_box_public_chat_url($existingToken)]);
                }
            }
            throw $e;
        }

        psyspace_json([
            'ok' => true,
            'created' => true,
            'chat_url' => trust_box_public_chat_url($token),
        ], 201);
    }

    if ($action === 'unlock' || $action === 'read' || $action === 'send') {
        $token = trim((string)($input['token'] ?? ''));
        $secretWord = trim((string)($input['secret_word'] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            psyspace_json(['ok' => false, 'error' => 'chat_unavailable'], 404);
        }
        if ($action === 'unlock') {
            $secretLength = function_exists('mb_strlen') ? mb_strlen($secretWord, 'UTF-8') : strlen($secretWord);
            if ($secretLength < 3 || $secretLength > 100 || strlen($secretWord) > 72) {
                psyspace_json(['ok' => false, 'error' => 'secret_invalid'], 403);
            }
            $stmt = $pdo->prepare(
                "SELECT id, secret_hash FROM trust_box_chats
                 WHERE token_hash = :token_hash AND status = 'open' AND content_deleted = 0
                 LIMIT 1"
            );
            $stmt->execute(['token_hash' => trust_box_token_hash($token)]);
            $chat = $stmt->fetch();
            if (!$chat) psyspace_json(['ok' => false, 'error' => 'chat_unavailable'], 404);
            if (empty($chat['secret_hash'])) {
                $set = $pdo->prepare('UPDATE trust_box_chats SET secret_hash = :secret_hash WHERE id = :id AND secret_hash IS NULL');
                $set->execute(['secret_hash' => password_hash($secretWord, PASSWORD_DEFAULT), 'id' => (int)$chat['id']]);
                if ($set->rowCount() !== 1) {
                    $check = $pdo->prepare('SELECT secret_hash FROM trust_box_chats WHERE id = :id LIMIT 1');
                    $check->execute(['id' => (int)$chat['id']]);
                    $stored = (string)$check->fetchColumn();
                    if ($stored === '' || !password_verify($secretWord, $stored)) {
                        if (trust_box_ip_burst($pdo)) {
                            psyspace_json(['ok' => false, 'error' => 'too_many_attempts'], 429);
                        }
                        psyspace_json(['ok' => false, 'error' => 'secret_invalid'], 403);
                    }
                }
            } elseif (!password_verify($secretWord, (string)$chat['secret_hash'])) {
                if (trust_box_ip_burst($pdo)) {
                    psyspace_json(['ok' => false, 'error' => 'too_many_attempts'], 429);
                }
                psyspace_json(['ok' => false, 'error' => 'secret_invalid'], 403);
            }
            psyspace_json(['ok' => true, 'unlocked' => true]);
        }
        if ($action === 'send') {
            // Блокируем строку чата на время отправки: психолог не сможет
            // одновременно закрыть чат и оставить сообщение после удаления.
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare(
                    "SELECT id, topic, status, secret_hash FROM trust_box_chats
                     WHERE token_hash = :token_hash AND status = 'open' AND content_deleted = 0
                     LIMIT 1 FOR UPDATE"
                );
                $stmt->execute(['token_hash' => trust_box_token_hash($token)]);
                $chat = $stmt->fetch();
                if (!$chat) {
                    $pdo->rollBack();
                    psyspace_json(['ok' => false, 'error' => 'chat_unavailable'], 404);
                }
                if (empty($chat['secret_hash']) || !password_verify($secretWord, (string)$chat['secret_hash'])) {
                    $pdo->rollBack();
                    trust_box_ip_burst($pdo);
                    psyspace_json(['ok' => false, 'error' => 'secret_invalid'], 403);
                }
                $chatId = (int)$chat['id'];
                $message = trim((string)($input['message'] ?? ''));
                $length = function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message);
                if ($length < 1 || $length > 5000) {
                    $pdo->rollBack();
                    psyspace_json(['ok' => false, 'error' => 'invalid_message'], 422);
                }
                $countStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM trust_box_messages WHERE chat_id = :chat_id AND sender = 'student'
                     AND created_at >= UTC_TIMESTAMP() - INTERVAL 1 HOUR"
                );
                $countStmt->execute(['chat_id' => $chatId]);
                if ((int)$countStmt->fetchColumn() >= 30) {
                    $pdo->rollBack();
                    psyspace_json(['ok' => false, 'error' => 'message_limit'], 429);
                }
                $insert = $pdo->prepare(
                    "INSERT INTO trust_box_messages (chat_id, sender, user_id, message_cipher, created_at)
                     VALUES (:chat_id, 'student', NULL, :message_cipher, UTC_TIMESTAMP())"
                );
                $insert->execute(['chat_id' => $chatId, 'message_cipher' => trust_box_encrypt($message)]);
                $pdo->prepare('UPDATE trust_box_chats SET updated_at = UTC_TIMESTAMP() WHERE id = :id')->execute(['id' => $chatId]);
                $pdo->commit();
                trust_box_notify_staff($pdo, $chatId, 'new_message');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        } else {
            $stmt = $pdo->prepare(
                "SELECT id, topic, status, secret_hash FROM trust_box_chats
                 WHERE token_hash = :token_hash AND status = 'open' AND content_deleted = 0
                 LIMIT 1"
            );
            $stmt->execute(['token_hash' => trust_box_token_hash($token)]);
            $chat = $stmt->fetch();
            if (!$chat) psyspace_json(['ok' => false, 'error' => 'chat_unavailable'], 404);
            if (empty($chat['secret_hash']) || !password_verify($secretWord, (string)$chat['secret_hash'])) {
                if (trust_box_ip_burst($pdo)) {
                    psyspace_json(['ok' => false, 'error' => 'too_many_attempts'], 429);
                }
                psyspace_json(['ok' => false, 'error' => 'secret_invalid'], 403);
            }
            $chatId = (int)$chat['id'];
        }

        $messagesStmt = $pdo->prepare(
            'SELECT id, sender, message_cipher, created_at FROM trust_box_messages
             WHERE chat_id = :chat_id ORDER BY id ASC LIMIT 500'
        );
        $messagesStmt->execute(['chat_id' => $chatId]);
        $messages = [];
        foreach ($messagesStmt->fetchAll() as $row) {
            $messages[] = [
                'id' => (int)$row['id'],
                'sender' => (string)$row['sender'],
                'message' => trust_box_decrypt((string)$row['message_cipher']),
                'created_at' => (string)$row['created_at'],
            ];
        }
        psyspace_json([
            'ok' => true,
            'topic' => (string)$chat['topic'],
            'status' => (string)$chat['status'],
            'messages' => $messages,
        ]);
    }

    psyspace_json(['ok' => false, 'error' => 'unknown_action'], 400);
} catch (Throwable $e) {
    error_log('[PsySpace Trust Box public] ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
