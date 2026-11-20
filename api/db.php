<?php
declare(strict_types=1);

/**
 * Внутренний модуль подключения PsySpace к MySQL.
 * Подключается другими PHP-файлами через require_once.
 * Прямой HTTP-доступ закрыт правилами .htaccess.
 */

function psyspace_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $configPath = __DIR__ . '/config.php';

    if (!is_file($configPath) || !is_readable($configPath)) {
        throw new RuntimeException('PsySpace configuration is unavailable.');
    }

    $config = require $configPath;

    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        throw new RuntimeException('PsySpace configuration is invalid.');
    }

    $settings = $config['db'];
    foreach (['host', 'name', 'user', 'password', 'charset'] as $key) {
        if (!isset($settings[$key]) || !is_string($settings[$key]) || $settings[$key] === '') {
            throw new RuntimeException('PsySpace database settings are incomplete.');
        }
    }

    if (!extension_loaded('pdo_mysql')) {
        throw new RuntimeException('PDO MySQL extension is unavailable.');
    }

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $settings['host'],
        $settings['name'],
        $settings['charset']
    );

    $pdo = new PDO($dsn, $settings['user'], $settings['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}
