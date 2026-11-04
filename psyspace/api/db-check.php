<?php
declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');

try {
    $config = require __DIR__ . '/config.php';
    $db = $config['db'];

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
    echo "База данных: " . $result['db_name'];
} catch (Throwable $e) {
    http_response_code(500);
    echo "Ошибка подключения. Проверь настройки config.php и доступность MySQL.";
}
