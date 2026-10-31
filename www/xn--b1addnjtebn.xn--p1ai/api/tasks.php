<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function arbrTasksRespond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    arbrTasksRespond(405, [
        'success' => false,
        'error' => 'method_not_allowed',
        'message' => 'Используйте GET.'
    ]);
}

$configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';

if (!is_file($configPath) || !is_readable($configPath)) {
    error_log('ARBR tasks API: database configuration unavailable.');
    arbrTasksRespond(500, [
        'success' => false,
        'error' => 'server_configuration_error',
        'message' => 'Сервис временно недоступен.'
    ]);
}

try {
    $config = require $configPath;

    if (!is_array($config)) {
        throw new RuntimeException('Invalid database configuration.');
    }

    foreach (['host', 'database', 'username', 'password'] as $key) {
        if (!array_key_exists($key, $config)) {
            throw new RuntimeException('Missing database configuration key.');
        }
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        (string) $config['host'],
        (int) ($config['port'] ?? 3306),
        (string) $config['database']
    );

    $pdo = new PDO(
        $dsn,
        (string) $config['username'],
        (string) $config['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $statement = $pdo->query("
        SELECT
            id,
            title,
            summary,
            description,
            instructions,
            category,
            reward_amount,
            reward_label,
            start_at,
            deadline_at,
            status,
            sort_order,
            button_text,
            button_url,
            published_at,
            completed_at,
            created_at,
            updated_at
        FROM arbr_tasks
        WHERE status = 'published'
          AND (start_at IS NULL OR start_at <= NOW())
          AND (deadline_at IS NULL OR deadline_at >= NOW())
        ORDER BY sort_order ASC, published_at DESC, id DESC
        LIMIT 100
    ");

    $tasks = $statement->fetchAll();

    foreach ($tasks as &$task) {
        $task['id'] = (int) $task['id'];
        $task['reward_amount'] = (int) $task['reward_amount'];
        $task['sort_order'] = (int) $task['sort_order'];
    }
    unset($task);

    arbrTasksRespond(200, [
        'success' => true,
        'count' => count($tasks),
        'tasks' => $tasks
    ]);
} catch (Throwable $error) {
    error_log('ARBR tasks API error: ' . $error->getMessage());

    arbrTasksRespond(500, [
        'success' => false,
        'error' => 'server_error',
        'message' => 'Не удалось загрузить задания.'
    ]);
}
