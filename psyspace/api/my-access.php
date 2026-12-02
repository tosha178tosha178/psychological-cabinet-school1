<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
psyspace_require_method('GET');
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);

    // После чтения пользователя больше не держим блокировку PHP-сессии:
    // расчёт разрешений и списков классов выполняется без блокировки других API.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    if (psyspace_is_admin($user)) {
        $permissions = psyspace_permission_codes();
        $stmt = $pdo->query('SELECT id FROM classes WHERE is_active = 1');
        $classIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } elseif (($user['role'] ?? '') === 'psychologist') {
        // Психолог работает со всеми активными классами без индивидуальных привязок.
        $stmt = $pdo->prepare('SELECT permission_code FROM user_permissions WHERE user_id = :id ORDER BY permission_code');
        $stmt->execute(['id' => (int)$user['id']]);
        $permissions = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $permissions = array_merge($permissions, ['classes.view', 'students.view', 'contacts.view', 'support.view', 'diagnostics.view']);
        $stmt = $pdo->query('SELECT id FROM classes WHERE is_active = 1');
        $classIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } else {
        $stmt = $pdo->prepare('SELECT permission_code FROM user_permissions WHERE user_id = :id ORDER BY permission_code');
        $stmt->execute(['id' => (int)$user['id']]);
        $permissions = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt = $pdo->prepare('SELECT class_id FROM user_class_access WHERE user_id = :id ORDER BY class_id');
        $stmt->execute(['id' => (int)$user['id']]);
        $classIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    if (($user['role'] ?? '') === 'class_teacher' && count($classIds) === 1) {
        $permissions[] = 'support.view';
    }

    // Role-level menu visibility is separate from individual API permissions.
    if (psyspace_is_admin($user)) {
        $menuPages = psyspace_sidebar_menu_codes();
    } else {
        $menuStmt = $pdo->prepare('SELECT menu_code FROM role_sidebar_menu WHERE role_code = :role ORDER BY menu_code');
        $menuStmt->execute(['role' => (string)$user['role']]);
        $savedMenuPages = $menuStmt->fetchAll(PDO::FETCH_COLUMN);
        $menuPages = $savedMenuPages ?: psyspace_sidebar_menu_codes();
        // Existing role configurations predate the extended dashboard toggles.
        // Keep new items visible until an administrator explicitly saves the expanded settings.
        if (!in_array('visibility-v2', $savedMenuPages, true)) {
            $menuPages = array_merge($menuPages, ['quick-diagnostics', 'home-today-work', 'week', 'emergency']);
        }
        $menuPages = array_values(array_diff(array_unique($menuPages), ['visibility-v2']));
    }
    psyspace_json(['ok' => true, 'role' => $user['role'], 'permissions' => array_values(array_unique($permissions)), 'class_ids' => $classIds, 'menu_pages' => array_values(array_unique($menuPages))]);
} catch (Throwable $e) {
    error_log('[PsySpace] Current access failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
