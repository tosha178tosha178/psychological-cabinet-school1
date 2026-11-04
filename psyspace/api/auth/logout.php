<?php
declare(strict_types=1);
require_once __DIR__ . '/../_init.php';

psyspace_require_method('POST');
psyspace_check_same_origin();
psyspace_start_session();

$body = psyspace_read_json();
$token = $body['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
$stored = $_SESSION['psyspace_csrf'] ?? '';

if (!is_string($token) || !is_string($stored) || $stored === '' || !hash_equals($stored, $token)) {
    psyspace_json(['ok' => false, 'error' => 'csrf_failed'], 403);
}

$_SESSION = [];
$params = session_get_cookie_params();
setcookie(session_name(), '', [
    'expires' => time() - 3600,
    'path' => $params['path'],
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_destroy();
psyspace_json(['ok' => true]);
