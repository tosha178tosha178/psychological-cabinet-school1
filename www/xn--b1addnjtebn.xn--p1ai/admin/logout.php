<?php
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Strict',
    'path' => '/',
]);

session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php', true, 303);
    exit;
}

$csrf = $_POST['csrf'] ?? '';
$expected = $_SESSION['arbr_admin_csrf'] ?? '';

if (
    !is_string($csrf) ||
    !is_string($expected) ||
    $expected === '' ||
    !hash_equals($expected, $csrf)
) {
    http_response_code(403);
    exit('Проверка безопасности не пройдена. Обновите страницу и попробуйте снова.');
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => '/',
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Strict',
    ]);
}

session_destroy();

header('Location: login.php', true, 303);
exit;

