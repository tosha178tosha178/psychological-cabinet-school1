<?php
declare(strict_types=1);

require_once __DIR__ . '/../_init.php';

psyspace_require_method('GET');

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);

    if (empty($_SESSION['psyspace_csrf'])) {
        $_SESSION['psyspace_csrf'] = bin2hex(random_bytes(32));
    }

    psyspace_json([
        'ok' => true,
        'user' => [
            'id' => (int)$user['id'],
            'login' => (string)$user['login'],
            'full_name' => (string)$user['full_name'],
            'bio' => (string)($user['bio'] ?? ''),
            'avatar_url' => !empty($user['avatar_path']) ? (string)$user['avatar_path'] : null,
            'role' => (string)$user['role'],
        ],
        'csrf_token' => $_SESSION['psyspace_csrf'],
    ]);
} catch (Throwable $e) {
    error_log('[PsySpace] Session API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
