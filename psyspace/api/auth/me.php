<?php
declare(strict_types=1);

require_once __DIR__ . '/../_init.php';

psyspace_require_method('GET');

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $profile = [];
    try {
        $profileStmt = $pdo->prepare('SELECT bio, avatar_path FROM users WHERE id = :id LIMIT 1');
        $profileStmt->execute(['id' => (int)$user['id']]);
        $profile = $profileStmt->fetch() ?: [];
    } catch (PDOException $profileError) {
        // До применения миграции профильные поля могут отсутствовать; вход в кабинет должен продолжать работать.
        error_log('[PsySpace] Profile fields are not available yet: ' . $profileError->getMessage());
    }

    if (empty($_SESSION['psyspace_csrf'])) {
        $_SESSION['psyspace_csrf'] = bin2hex(random_bytes(32));
    }

    psyspace_json([
        'ok' => true,
        'user' => [
            'id' => (int)$user['id'],
            'login' => (string)$user['login'],
            'full_name' => (string)$user['full_name'],
            'bio' => (string)($profile['bio'] ?? ''),
            'avatar_url' => !empty($profile['avatar_path']) ? (string)$profile['avatar_path'] : null,
            'role' => (string)$user['role'],
        ],
        'csrf_token' => $_SESSION['psyspace_csrf'],
    ]);
} catch (Throwable $e) {
    error_log('[PsySpace] Session API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
