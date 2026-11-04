<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: text/plain; charset=utf-8');

$configPath = __DIR__ . '/config.php';

if (!is_file($configPath) || !is_readable($configPath)) {
    http_response_code(500);
    echo "CONFIG_NOT_FOUND: файл config.php не найден в папке api или недоступен для чтения.";
    exit;
}

try {
    $config = require $configPath;

    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        throw new RuntimeException('Invalid configuration structure');
    }

    $db = $config['db'];
    foreach (['host', 'name', 'user', 'password', 'charset'] as $key) {
        if (!isset($db[$key]) || !is_string($db[$key]) || $db[$key] === '') {
            throw new RuntimeException('Missing database setting');
        }
    }

    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('pdo_mysql extension is unavailable');
    }

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $db['host'],
        $db['name'],
        $db['charset']
    );

    $pdo = new PDO($dsn, $db['user'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $result = $pdo->query('SELECT DATABASE() AS db_name')->fetch();

    echo "OK: подключение установлено.\n";
    echo "База данных: " . (string)($result['db_name'] ?? '');
} catch (Throwable $e) {
    http_response_code(500);
    echo "DB_CONNECTION_FAILED: проверь настройки config.php, права пользователя MySQL и доступность MySQL.";
}
