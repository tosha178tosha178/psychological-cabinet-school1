<?php
declare(strict_types=1);

/*
 * ARBR Agent Hub
 * PHP 8.0+
 * Не публикуйте этот файл и не передавайте его содержимое посторонним.
 */

define('ARBR_DB_HOST', '127.0.0.1');
define('ARBR_DB_NAME', 'u3674659_agents_ARBR');
define('ARBR_DB_USER', 'u3674659_tosha_178');
define('ARBR_DB_PASS', 'Gfhjkm1819+=');

/*
 * Замените значение ниже на собственный случайный секрет
 * длиной не менее 64 символов.
 */

define('ARBR_SETUP_KEY', 'ARBR_SETUP_7fN4xQ9vLm2Kp8RzW5cH1sY6bT3dJ0uA');

function arbr_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . ARBR_DB_HOST
        . ';dbname=' . ARBR_DB_NAME
        . ';charset=utf8mb4';

    $pdo = new PDO($dsn, ARBR_DB_USER, ARBR_DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function arbr_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (headers_sent()) {
        throw new RuntimeException('Session headers already sent.');
    }

    $isHttps = !empty($_SERVER['HTTPS'])
        && strtolower((string) $_SERVER['HTTPS']) !== 'off';

    if (!$isHttps) {
        throw new RuntimeException(
            'HTTPS is required for ARBR authentication.'
        );
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_name('ARBRSESSID');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/arbr-agents/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}
