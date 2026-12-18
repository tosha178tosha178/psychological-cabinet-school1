<?php
declare(strict_types=1);

require_once __DIR__ . '/../_init.php';

psyspace_require_method('POST');
psyspace_check_same_origin();

$input = psyspace_read_json();
$login = trim((string)($input['login'] ?? ''));
$password = (string)($input['password'] ?? '');

if ($login === '' || $password === '' || strlen($login) > 190 || strlen($password) > 4096) {
    psyspace_json(['ok' => false, 'error' => 'invalid_credentials'], 400);
}

try {
    $pdo = psyspace_db();
    $stmt = $pdo->prepare(
        'SELECT id, login, password_hash, full_name, role, is_active
         FROM users
         WHERE login = :login
         LIMIT 1'
    );
    $stmt->execute(['login' => $login]);
    $user = $stmt->fetch();

    if (!$user || (int)$user['is_active'] !== 1 || !password_verify($password, (string)$user['password_hash'])) {
        psyspace_json(['ok' => false, 'error' => 'invalid_credentials'], 401);
    }

    psyspace_start_session();
    session_regenerate_id(true);

    unset($_SESSION['psyspace_original_user_id'], $_SESSION['psyspace_acting_as_user_id'],
        $_SESSION['psyspace_profile_grants'], $_SESSION['psyspace_profile_pending']);
    $_SESSION['psyspace_user_id'] = (int)$user['id'];
    $_SESSION['psyspace_last_activity'] = time();
    $_SESSION['psyspace_csrf'] = bin2hex(random_bytes(32));

    psyspace_json([
        'ok' => true,
        'user' => [
            'id' => (int)$user['id'],
            'login' => (string)$user['login'],
            'full_name' => (string)$user['full_name'],
            'role' => (string)$user['role'],
        ],
        'csrf_token' => $_SESSION['psyspace_csrf'],
    ]);
} catch (Throwable $e) {
    error_log('[PsySpace] Login API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
