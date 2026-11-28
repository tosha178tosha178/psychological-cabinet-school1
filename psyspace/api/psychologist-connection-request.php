<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/notifications-lib.php';

psyspace_require_method('POST');
psyspace_check_same_origin();
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (($user['role'] ?? '') !== 'class_teacher'
        && in_array(($user['role'] ?? ''), ['admin', 'psychologist'], true)
        || (($user['role'] ?? '') !== 'class_teacher'
            && !psyspace_user_has_permission($pdo, $user, 'classes.view')
            && !psyspace_user_has_permission($pdo, $user, 'students.view'))
    ) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);

    $input = psyspace_read_json();
    $providedCsrf = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $knownCsrf = $_SESSION['psyspace_csrf'] ?? '';
    if (!is_string($providedCsrf) || !is_string($knownCsrf) || $knownCsrf === '' || !hash_equals($knownCsrf, $providedCsrf)) {
        psyspace_json(['ok' => false, 'error' => 'csrf_failed'], 403);
    }

    $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$classId || $classId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
    psyspace_require_class_access($pdo, $user, (int)$classId);

    $requestText = trim((string)($input['request_text'] ?? ''));
    if ($requestText === '') psyspace_json(['ok' => false, 'error' => 'request_required'], 400);
    if (psyspace_text_length($requestText) > 250) psyspace_json(['ok' => false, 'error' => 'request_too_long'], 400);

    $classStmt = $pdo->prepare('SELECT name FROM classes WHERE id = :id AND is_active = 1 LIMIT 1');
    $classStmt->execute(['id' => (int)$classId]);
    $className = (string)($classStmt->fetchColumn() ?: '');
    if ($className === '') psyspace_json(['ok' => false, 'error' => 'class_not_found'], 404);

    $pdo->exec("CREATE TABLE IF NOT EXISTS psychologist_connection_requests (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        requester_id BIGINT UNSIGNED NOT NULL,
        class_id BIGINT UNSIGNED NOT NULL,
        request_text TEXT NOT NULL,
        status VARCHAR(24) NOT NULL DEFAULT 'new',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_psychologist_connection_status (status, created_at),
        KEY idx_psychologist_connection_class (class_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $recipients = psyspace_notification_staff_ids($pdo);
    if (!$recipients) psyspace_json(['ok' => false, 'error' => 'psychologist_unavailable'], 503);
    $shortClass = function_exists('mb_substr') ? mb_substr($className, 0, 60, 'UTF-8') : substr($className, 0, 60);
    $requesterName = (string)($user['full_name'] ?? 'Классный руководитель');
    $shortRequester = function_exists('mb_substr') ? mb_substr($requesterName, 0, 70, 'UTF-8') : substr($requesterName, 0, 70);
    $message = 'Класс: ' . $shortClass . ' · От: ' . $shortRequester . ' · Запрос: ' . $requestText;
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare('INSERT INTO psychologist_connection_requests (requester_id, class_id, request_text, status) VALUES (:requester_id, :class_id, :request_text, "new")');
        $insert->execute(['requester_id' => (int)$user['id'], 'class_id' => (int)$classId, 'request_text' => $requestText]);
        $requestId = (int)$pdo->lastInsertId();
        $notificationId = psyspace_notification_store(
            $pdo, $user, 'psychologist_connection_request',
            'Запрос на подключение психолога', $message,
            'consultations', $requestId, $recipients
        );
        if (!$notificationId) throw new RuntimeException('notification_failed');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    psyspace_json(['ok' => true, 'request_id' => $requestId], 201);
} catch (Throwable $e) {
    error_log('[PsySpace] Psychologist connection request failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
