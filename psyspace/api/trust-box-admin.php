<?php
declare(strict_types=1);
require_once __DIR__ . '/trust-box-common.php';

psyspace_require_method($_SERVER['REQUEST_METHOD'] === 'GET' ? 'GET' : 'POST');

try {
    $pdo = psyspace_db();
    $user = trust_box_require_staff($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $id = (int)($_GET['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare(
                'SELECT id, topic, status, saved, risk_flag, content_deleted, created_at, updated_at, closed_at
                 FROM trust_box_chats WHERE id = :id LIMIT 1'
            );
            $stmt->execute(['id' => $id]);
            $chat = $stmt->fetch();
            if (!$chat) psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
            $messages = [];
            if ((int)$chat['content_deleted'] !== 1) {
                $messageStmt = $pdo->prepare(
                    'SELECT id, sender, message_cipher, created_at FROM trust_box_messages
                     WHERE chat_id = :chat_id ORDER BY id ASC LIMIT 500'
                );
                $messageStmt->execute(['chat_id' => $id]);
                foreach ($messageStmt->fetchAll() as $row) {
                    $messages[] = [
                        'id' => (int)$row['id'],
                        'sender' => (string)$row['sender'],
                        'message' => trust_box_decrypt((string)$row['message_cipher']),
                        'created_at' => (string)$row['created_at'],
                    ];
                }
            }
            psyspace_json(['ok' => true, 'chat' => $chat, 'messages' => $messages]);
        }

        $stmt = $pdo->query(
            "SELECT id, topic, status, saved, risk_flag, content_deleted, created_at, updated_at, closed_at
             FROM trust_box_chats ORDER BY (status = 'open') DESC, updated_at DESC LIMIT 300"
        );
        psyspace_json(['ok' => true, 'chats' => $stmt->fetchAll()]);
    }

    psyspace_check_same_origin();
    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $action = (string)($input['action'] ?? '');
    $chatId = (int)($input['chat_id'] ?? 0);
    if ($chatId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_chat'], 422);

    // Все действия над одним чатом сериализуются блокировкой строки.
    $pdo->beginTransaction();
    try {
        $chatStmt = $pdo->prepare(
            'SELECT id, status, content_deleted FROM trust_box_chats WHERE id = :id LIMIT 1 FOR UPDATE'
        );
        $chatStmt->execute(['id' => $chatId]);
        $chat = $chatStmt->fetch();
        if (!$chat) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
        }

        if ($action === 'delete') {
            // Полное удаление доступно только администратору.
            if ((string)($user['role'] ?? '') !== 'admin') {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
            }
            // Сообщения удаляются каскадно через FK trust_box_messages.chat_id.
            $delete = $pdo->prepare('DELETE FROM trust_box_chats WHERE id = :id');
            $delete->execute(['id' => $chatId]);
            if ($delete->rowCount() !== 1) {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
            }
            $pdo->commit();
            psyspace_json(['ok' => true, 'deleted' => true, 'chat_id' => $chatId]);
        }

        if ($action === 'reply') {
            if ($chat['status'] !== 'open') {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'chat_closed'], 409);
            }
            $message = trim((string)($input['message'] ?? ''));
            $length = function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message);
            if ($length < 1 || $length > 5000) {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'invalid_message'], 422);
            }
            $insert = $pdo->prepare(
                "INSERT INTO trust_box_messages (chat_id, sender, user_id, message_cipher, created_at)
                 VALUES (:chat_id, 'psychologist', :user_id, :message_cipher, UTC_TIMESTAMP())"
            );
            $insert->execute([
                'chat_id' => $chatId,
                'user_id' => (int)$user['id'],
                'message_cipher' => trust_box_encrypt($message),
            ]);
            $pdo->prepare('UPDATE trust_box_chats SET updated_at = UTC_TIMESTAMP() WHERE id = :id')->execute(['id' => $chatId]);
            $pdo->commit();
            psyspace_json(['ok' => true, 'sent' => true]);
        }

        if ($action === 'close') {
            if ($chat['status'] !== 'open') {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'chat_already_closed'], 409);
            }
            $save = !empty($input['save_dialog']);
            if (!$save) {
                $deleteMessages = $pdo->prepare('DELETE FROM trust_box_messages WHERE chat_id = :chat_id');
                $deleteMessages->execute(['chat_id' => $chatId]);
            }
            $update = $pdo->prepare(
                "UPDATE trust_box_chats
                 SET status = 'closed',
                     saved = :saved,
                     content_deleted = :content_deleted,
                     token_hash = NULL,
                     token_cipher = NULL,
                     device_hash = NULL,
                     closed_at = UTC_TIMESTAMP(),
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = 'open'"
            );
            $update->execute([
                'saved' => $save ? 1 : 0,
                'content_deleted' => $save ? 0 : 1,
                'id' => $chatId,
            ]);
            $pdo->commit();
            psyspace_json([
                'ok' => true,
                'closed' => true,
                'saved' => $save,
                'public_chat_revoked' => true,
            ]);
        }

        $pdo->rollBack();
        psyspace_json(['ok' => false, 'error' => 'unknown_action'], 400);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
} catch (Throwable $e) {
    error_log('[PsySpace Trust Box admin] ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
