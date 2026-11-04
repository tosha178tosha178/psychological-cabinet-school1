<?php
declare(strict_types=1);

/**
 * Одноразовое создание первой учётной записи администратора PsySpace.
 * После успешного создания администратора удалите этот файл с сервера.
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function setup_response(string $message, bool $success = false, int $status = 200): never
{
    http_response_code($status);
    $safe = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $heading = $success ? 'Администратор создан' : 'Первоначальная настройка PsySpace';
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PsySpace — настройка</title><style>body{margin:0;background:#f3f6f3;color:#1d3028;font:16px/1.55 Arial,sans-serif;display:grid;min-height:100vh;place-items:center;padding:20px}.card{width:min(100%,480px);background:#fff;border:1px solid #e1e9e2;border-radius:18px;padding:28px;box-shadow:0 12px 35px #193d2b12}h1{font-size:23px;margin:0 0 12px}p{color:#58675e}.ok{color:#176b43;font-weight:bold}</style></head><body><main class="card"><h1>' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h1><p>' . $safe . '</p></main></body></html>';
    exit;
}

function setup_is_https(): bool
{
    return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string)$_SERVER['HTTPS']) !== 'off';
}

if (!setup_is_https()) {
    setup_response('Для настройки требуется защищённое HTTPS-соединение.', false, 400);
}

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    setup_response('Серверная конфигурация недоступна. Обратитесь к администратору хостинга.', false, 500);
}
$config = require $configPath;
$setupKey = is_array($config) ? ($config['setup_key'] ?? null) : null;
if (!is_string($setupKey) || strlen($setupKey) < 32 || str_contains($setupKey, 'ВПИШИТЕ')) {
    setup_response('Первоначальная настройка ещё не подготовлена. Сначала добавьте секретный ключ в config.php на сервере.', false, 503);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>PsySpace — создание администратора</title><style>:root{color-scheme:light}*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:20px;background:#f3f6f3;color:#1d3028;font:15px/1.5 Arial,sans-serif}.card{width:min(100%,500px);background:#fff;border:1px solid #e1e9e2;border-radius:18px;padding:28px;box-shadow:0 12px 35px #193d2b12}h1{margin:0 0 8px;font-size:25px}.intro{color:#66756c;margin:0 0 22px}.field{display:block;margin:15px 0 6px;font-weight:600;font-size:13px}input{width:100%;padding:12px;border:1px solid #d8e2da;border-radius:9px;font:inherit}button{width:100%;margin-top:20px;padding:13px;border:0;border-radius:10px;background:#247a55;color:white;font-weight:700;font-size:15px}button:hover{background:#153e30}.hint{font-size:12px;color:#738077;margin-top:6px}.privacy{margin-top:18px;padding:12px;background:#f1f7f2;border-radius:10px;font-size:12px;color:#58675e}</style></head><body><main class="card"><h1>Создание администратора</h1><p class="intro">Создайте первую учётную запись PsySpace. Форма доступна только до появления первой записи в таблице пользователей.</p><form method="post" autocomplete="off"><label class="field" for="setup_key">Секретный ключ настройки</label><input id="setup_key" name="setup_key" type="password" required minlength="32" autocomplete="off"><label class="field" for="full_name">Имя администратора</label><input id="full_name" name="full_name" type="text" required maxlength="190" autocomplete="name"><label class="field" for="login">Логин</label><input id="login" name="login" type="text" required minlength="3" maxlength="64" pattern="[A-Za-z0-9._-]+" autocomplete="username"><div class="hint">Латинские буквы, цифры, точка, дефис и подчёркивание.</div><label class="field" for="password">Пароль</label><input id="password" name="password" type="password" required minlength="14" maxlength="4096" autocomplete="new-password"><div class="hint">Не менее 14 символов. Используйте уникальный пароль.</div><button type="submit">Создать администратора</button></form><div class="privacy">Пароль будет сохранён в базе данных только в виде криптографического хеша.</div></main></body></html>';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: GET, POST');
    setup_response('Метод запроса не поддерживается.', false, 405);
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $originParts = parse_url($origin);
    $originScheme = is_array($originParts) ? strtolower((string)($originParts['scheme'] ?? '')) : '';
    $originHost = is_array($originParts) ? strtolower(rtrim((string)($originParts['host'] ?? ''), '.')) : '';
    $originPort = is_array($originParts) ? ($originParts['port'] ?? null) : null;

    // Браузеры передают IDN-домены в Origin в ASCII/Punycode,
    // тогда как HTTP_HOST на хостинге может содержать Unicode.
    // Проверяем именно разрешённый домен PsySpace, а не сравниваем
    // две строковые формы одного и того же IDN-адреса.
    $allowedHosts = [
        'xn--b1addnjtebn.xn--p1ai',
        'древокоин.рф',
    ];

    if (
        $originScheme !== 'https'
        || !in_array($originHost, $allowedHosts, true)
        || ($originPort !== null && $originPort !== 443)
    ) {
        setup_response('Запрос отклонён.', false, 403);
    }
}

$input = $_POST;
$key = is_string($input['setup_key'] ?? null) ? $input['setup_key'] : '';
$fullName = trim(is_string($input['full_name'] ?? null) ? $input['full_name'] : '');
$login = trim(is_string($input['login'] ?? null) ? $input['login'] : '');
$password = is_string($input['password'] ?? null) ? $input['password'] : '';

if (!hash_equals($setupKey, $key)) {
    setup_response('Секретный ключ неверен. Проверьте его и повторите попытку.', false, 403);
}
if ($fullName === '' || strlen($fullName) > 190 || !preg_match('/^[A-Za-z0-9._-]{3,64}$/D', $login) || strlen($password) < 14 || strlen($password) > 4096) {
    setup_response('Проверьте имя, логин и пароль. Пароль должен содержать не менее 14 символов.', false, 400);
}

require_once __DIR__ . '/db.php';
$pdo = null;
$lockAcquired = false;

try {
    $pdo = psyspace_db();
    $lock = $pdo->query("SELECT GET_LOCK('psyspace_initial_admin_setup', 10)")->fetchColumn();
    if ((int)$lock !== 1) {
        setup_response('Не удалось начать настройку. Повторите попытку позже.', false, 503);
    }
    $lockAcquired = true;

    $count = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($count !== 0) {
        setup_response('Первоначальная настройка уже завершена: в системе существует пользователь. Удалите файл initial-admin-setup.php с сервера.', false, 409);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    if (!is_string($hash) || $hash === '') {
        throw new RuntimeException('Password hashing failed.');
    }

    $stmt = $pdo->prepare(
        "INSERT INTO users (login, password_hash, full_name, role, is_active, created_at, updated_at)
         VALUES (:login, :password_hash, :full_name, 'admin', 1, NOW(), NOW())"
    );
    $stmt->execute([
        'login' => $login,
        'password_hash' => $hash,
        'full_name' => $fullName,
    ]);

    setup_response('Первая учётная запись администратора создана. Теперь немедленно удалите файл initial-admin-setup.php с сервера. Затем войдите в PsySpace.', true);
} catch (PDOException $e) {
    error_log('[PsySpace] Initial admin setup failed: ' . $e->getMessage());
    setup_response('Не удалось создать учётную запись. Проверьте логин или обратитесь к администратору.', false, 500);
} catch (Throwable $e) {
    error_log('[PsySpace] Initial admin setup failed: ' . $e->getMessage());
    setup_response('Не удалось завершить настройку. Обратитесь к администратору.', false, 500);
} finally {
    if ($lockAcquired && $pdo instanceof PDO) {
        try {
            $pdo->query("SELECT RELEASE_LOCK('psyspace_initial_admin_setup')");
        } catch (Throwable $ignored) {
            error_log('[PsySpace] Could not release initial setup lock.');
        }
    }
}
