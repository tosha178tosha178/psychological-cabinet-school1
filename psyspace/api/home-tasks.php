<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
if ($method === 'POST') {
    psyspace_check_same_origin();
}

function home_tasks_valid_date($value): bool
{
    if (!is_string($value) || !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $userId = (int)$user['id'];

    // Персональные задачи главной страницы. Каждая запись принадлежит одной учётной записи.
    $pdo->exec("CREATE TABLE IF NOT EXISTS home_work_tasks (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        task_date DATE NOT NULL,
        title VARCHAR(180) NOT NULL,
        is_done TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_home_work_tasks_user_date (user_id, task_date, id),
        KEY idx_home_work_tasks_user_created (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if ($method === 'GET') {
        $date = $_GET['date'] ?? '';
        if (!home_tasks_valid_date($date)) {
            psyspace_json(['ok' => false, 'error' => 'invalid_date'], 400);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $stmt = $pdo->prepare(
            'SELECT id, task_date AS date, title, is_done AS done, created_at, updated_at
             FROM home_work_tasks
             WHERE user_id = :user_id AND task_date = :task_date
             ORDER BY id ASC'
        );
        $stmt->execute(['user_id' => $userId, 'task_date' => $date]);
        $tasks = $stmt->fetchAll();
        foreach ($tasks as &$task) {
            $task['id'] = (int)$task['id'];
            $task['done'] = (bool)$task['done'];
        }
        unset($task);
        psyspace_json(['ok' => true, 'tasks' => $tasks, 'date' => $date]);
    }

    $input = psyspace_read_json();
    psyspace_require_csrf_header();
    $action = (string)($input['action'] ?? '');

    if ($action === 'create') {
        $date = $input['date'] ?? null;
        $title = isset($input['title']) && is_string($input['title']) ? trim($input['title']) : '';
        $length = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title);
        if (!home_tasks_valid_date($date)) psyspace_json(['ok' => false, 'error' => 'invalid_date'], 400);
        if ($title === '' || $length > 180) psyspace_json(['ok' => false, 'error' => 'invalid_title'], 400);

        $stmt = $pdo->prepare(
            'INSERT INTO home_work_tasks (user_id, task_date, title)
             VALUES (:user_id, :task_date, :title)'
        );
        $stmt->execute(['user_id' => $userId, 'task_date' => $date, 'title' => $title]);
        psyspace_json([
            'ok' => true,
            'task' => [
                'id' => (int)$pdo->lastInsertId(),
                'date' => $date,
                'title' => $title,
                'done' => false
            ]
        ], 201);
    }

    $taskId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$taskId || $taskId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_task'], 400);

    if ($action === 'toggle') {
        $done = filter_var($input['done'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($done === null) psyspace_json(['ok' => false, 'error' => 'invalid_done'], 400);
        $stmt = $pdo->prepare(
            'UPDATE home_work_tasks SET is_done = :is_done
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute(['is_done' => $done ? 1 : 0, 'id' => $taskId, 'user_id' => $userId]);
        if ($stmt->rowCount() === 0) {
            $check = $pdo->prepare('SELECT 1 FROM home_work_tasks WHERE id = :id AND user_id = :user_id LIMIT 1');
            $check->execute(['id' => $taskId, 'user_id' => $userId]);
            if (!$check->fetchColumn()) psyspace_json(['ok' => false, 'error' => 'task_not_found'], 404);
        }
        psyspace_json(['ok' => true, 'id' => $taskId, 'done' => $done]);
    }

    if ($action === 'delete') {
        $stmt = $pdo->prepare('DELETE FROM home_work_tasks WHERE id = :id AND user_id = :user_id');
        $stmt->execute(['id' => $taskId, 'user_id' => $userId]);
        if ($stmt->rowCount() !== 1) psyspace_json(['ok' => false, 'error' => 'task_not_found'], 404);
        psyspace_json(['ok' => true, 'id' => $taskId, 'deleted' => true]);
    }

    psyspace_json(['ok' => false, 'error' => 'unknown_action'], 400);
} catch (Throwable $e) {
    error_log('[PsySpace] Home tasks API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
