<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
// Изменяющие запросы защищены CSRF-токеном из основной сессии.

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $userId = (int)$user['id'];

    if ($method === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

        $countStmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM psyspace_notification_recipients nr
             INNER JOIN psyspace_notifications n ON n.id = nr.notification_id
             WHERE nr.user_id = :user_id AND nr.read_at IS NULL'
        );
        $countStmt->execute(['user_id' => $userId]);
        $unread = (int)$countStmt->fetchColumn();

        $listStmt = $pdo->prepare(
            "SELECT n.id, n.event_type, n.title, n.message, n.target_page,
                    n.related_id, n.created_at, nr.read_at,
                    DATE_FORMAT(COALESCE(ce.start_at, c.consultation_date, c.desired_datetime), '%Y-%m-%d') AS target_date
             FROM psyspace_notification_recipients nr
             INNER JOIN psyspace_notifications n ON n.id = nr.notification_id
             LEFT JOIN calendar_events ce
               ON n.event_type IN ('calendar_event_created', 'testing_request_created')
              AND n.target_page = 'calendar'
              AND ce.id = n.related_id
             LEFT JOIN consultations c
               ON n.event_type IN ('consultation_created', 'consultation_status_changed', 'consultation_request_created')
              AND c.id = n.related_id
             WHERE nr.user_id = :user_id
             ORDER BY n.created_at DESC, n.id DESC
             LIMIT 100"
        );
        $listStmt->execute(['user_id' => $userId]);
        $items = $listStmt->fetchAll();
        foreach ($items as &$item) {
            $item['id'] = (int)$item['id'];
            $item['related_id'] = $item['related_id'] === null ? null : (int)$item['related_id'];
            $item['is_read'] = $item['read_at'] !== null;
            $item['target_date'] = $item['target_date'] === null ? null : (string)$item['target_date'];
            unset($item['read_at']);
        }
        unset($item);
        psyspace_json(['ok' => true, 'unread_count' => $unread, 'notifications' => $items]);
    }

    // Для этого endpoint принимаем CSRF-токен и в заголовке, и в JSON-теле.
    // Тело читаем один раз, чтобы одновременно проверить токен и получить действие.
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) psyspace_json(['ok' => false, 'error' => 'invalid_json'], 400);
    $providedCsrf = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $knownCsrf = $_SESSION['psyspace_csrf'] ?? '';
    if (
        !is_string($providedCsrf)
        || !is_string($knownCsrf)
        || $knownCsrf === ''
        || !hash_equals($knownCsrf, $providedCsrf)
    ) {
        psyspace_json(['ok' => false, 'error' => 'csrf_failed'], 403);
    }
    $action = (string)($input['action'] ?? '');

    if ($action === 'mark_read') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) psyspace_json(['ok' => false, 'error' => 'invalid_notification'], 400);
        $stmt = $pdo->prepare(
            'UPDATE psyspace_notification_recipients
             SET read_at = COALESCE(read_at, NOW())
             WHERE notification_id = :notification_id AND user_id = :user_id'
        );
        $stmt->execute(['notification_id' => (int)$id, 'user_id' => $userId]);

        // Не считаем запрос успешным только потому, что SQL выполнился:
        // проверяем, что уведомление действительно принадлежит пользователю и прочитано.
        $verifyStmt = $pdo->prepare(
            'SELECT read_at
             FROM psyspace_notification_recipients
             WHERE notification_id = :notification_id AND user_id = :user_id
             LIMIT 1'
        );
        $verifyStmt->execute(['notification_id' => (int)$id, 'user_id' => $userId]);
        $readAt = $verifyStmt->fetchColumn();
        if ($readAt === false) {
            psyspace_json(['ok' => false, 'error' => 'notification_not_found'], 404);
        }
        if ($readAt === null) {
            psyspace_json(['ok' => false, 'error' => 'notification_not_marked_read'], 500);
        }
    } elseif ($action === 'mark_all_read') {
        $stmt = $pdo->prepare(
            'UPDATE psyspace_notification_recipients
             SET read_at = NOW()
             WHERE user_id = :user_id AND read_at IS NULL'
        );
        $stmt->execute(['user_id' => $userId]);
    } elseif ($action === 'clear_all') {
        // Удаляем только персональные связи пользователя с уведомлениями.
        // Сами уведомления и связанные события других пользователей не затрагиваются.
        $stmt = $pdo->prepare(
            'DELETE FROM psyspace_notification_recipients WHERE user_id = :user_id'
        );
        $stmt->execute(['user_id' => $userId]);
    } else {
        psyspace_json(['ok' => false, 'error' => 'unknown_action'], 400);
    }

    $countStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM psyspace_notification_recipients
         WHERE user_id = :user_id AND read_at IS NULL'
    );
    $countStmt->execute(['user_id' => $userId]);
    $response = ['ok' => true, 'unread_count' => (int)$countStmt->fetchColumn()];
    if ($action === 'mark_read') {
        $response['notification_read'] = true;
    } elseif ($action === 'clear_all') {
        $response['notifications_cleared'] = true;
    }
    psyspace_json($response);
} catch (Throwable $e) {
    error_log('[PsySpace] Notifications API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
