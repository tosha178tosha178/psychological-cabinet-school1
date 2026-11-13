<?php
declare(strict_types=1);

require_once __DIR__ . '/../_init.php';

psyspace_require_method('GET');

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);

    // Сохраняем CSRF-токен и сразу освобождаем блокировку PHP-сессии.
    // Дальнейшие SQL-запросы профиля и меню не должны задерживать параллельные API.
    if (empty($_SESSION['psyspace_csrf'])) {
        $_SESSION['psyspace_csrf'] = bin2hex(random_bytes(32));
    }
    $csrfToken = (string)$_SESSION['psyspace_csrf'];
    $actingAsOriginalUserId = (int)($_SESSION['psyspace_original_user_id'] ?? 0);
    $actingAsPsychologistId = (int)($_SESSION['psyspace_acting_as_user_id'] ?? 0);
    if ($actingAsPsychologistId !== (int)$user['id']) $actingAsOriginalUserId = 0;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $sidebarPages = null;
    try {
        require_once __DIR__ . '/../permissions.php';
        $menuStmt = $pdo->prepare('SELECT menu_code FROM role_sidebar_menu WHERE role_code = :role_code ORDER BY menu_code');
        $menuStmt->execute(['role_code' => (string)$user['role']]);
        $savedMenu = array_values(array_filter($menuStmt->fetchAll(PDO::FETCH_COLUMN), static fn($code) => is_string($code) && in_array($code, psyspace_sidebar_menu_codes(), true)));
        if ($savedMenu) $sidebarPages = $savedMenu;
    } catch (PDOException $menuError) {
        // До применения миграции или для старых учётных записей оставляем стандартное меню.
        error_log('[PsySpace] Sidebar menu is not available yet: ' . $menuError->getMessage());
    }
    $actingAs = null;
    if ($actingAsOriginalUserId > 0) {
        $originalUserStmt = $pdo->prepare("SELECT id, login, full_name, role FROM users WHERE id = :id AND role IN ('admin', 'class_teacher') AND is_active = 1 LIMIT 1");
        $originalUserStmt->execute(['id' => $actingAsOriginalUserId]);
        $originalUser = $originalUserStmt->fetch();
        if ($originalUser) {
            $actingAs = [
                'id' => (int)$originalUser['id'],
                'login' => (string)$originalUser['login'],
                'full_name' => (string)$originalUser['full_name'],
                'role' => (string)$originalUser['role'],
            ];
        }
    }

    $profile = [];
    try {
        $profileStmt = $pdo->prepare('SELECT bio, avatar_path FROM users WHERE id = :id LIMIT 1');
        $profileStmt->execute(['id' => (int)$user['id']]);
        $profile = $profileStmt->fetch() ?: [];
    } catch (PDOException $profileError) {
        // До применения миграции профильные поля могут отсутствовать; вход в кабинет должен продолжать работать.
        error_log('[PsySpace] Profile fields are not available yet: ' . $profileError->getMessage());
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
            'sidebar_pages' => $sidebarPages,
            'acting_as' => $actingAs,
        ],
        'csrf_token' => $csrfToken,
    ]);
} catch (Throwable $e) {
    error_log('[PsySpace] Session API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
