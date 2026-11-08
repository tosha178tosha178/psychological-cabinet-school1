<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['POST', 'PATCH'], true)) {
    header('Allow: POST, PATCH');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
psyspace_check_same_origin();
try {
    $pdo = psyspace_db();
    $admin = psyspace_require_auth($pdo);
    if (!psyspace_is_admin($admin)) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    psyspace_require_csrf_header();
    $input = psyspace_read_json();

    if ($method === 'POST') {
        $login = trim((string)($input['login'] ?? ''));
        $fullName = trim((string)($input['full_name'] ?? ''));
        $password = (string)($input['password'] ?? '');
        $role = (string)($input['role'] ?? 'psychologist');
        $roleName = trim((string)($input['role_name'] ?? ''));
        $classId = null;
        if (!preg_match('/^[A-Za-z0-9._-]{3,100}$/', $login) ||
            $fullName === '' || psyspace_text_length($fullName) > 200 ||
            strlen($password) < 14 || strlen($password) > 4096) {
            psyspace_json(['ok' => false, 'error' => 'invalid_user_data'], 400);
        }
        if ($role === '__new__') {
            if ($roleName === '' || psyspace_text_length($roleName) > 80) psyspace_json(['ok' => false, 'error' => 'invalid_role_name'], 400);
            $role = 'custom_' . substr(hash('sha256', function_exists('mb_strtolower') ? mb_strtolower($roleName, 'UTF-8') : strtolower($roleName)), 0, 16);
        } else {
            $roleCheck = $pdo->prepare('SELECT role_code FROM user_roles WHERE role_code = :code LIMIT 1');
            $roleCheck->execute(['code' => $role]);
            if (!$roleCheck->fetchColumn()) psyspace_json(['ok' => false, 'error' => 'invalid_role'], 400);
        }
        $requestedMenu = $input['menu_pages'] ?? psyspace_sidebar_menu_codes();
        if (!is_array($requestedMenu)) psyspace_json(['ok' => false, 'error' => 'invalid_menu'], 400);
        $menuPages = [];
        foreach ($requestedMenu as $menuCode) {
            if (!is_string($menuCode) || !in_array($menuCode, psyspace_sidebar_menu_codes(), true)) {
                psyspace_json(['ok' => false, 'error' => 'invalid_menu'], 400);
            }
            $menuPages[] = $menuCode;
        }
        $menuPages = array_values(array_unique($menuPages));
        if (!in_array('home', $menuPages, true)) $menuPages[] = 'home';

        if ($role === 'class_teacher') {
            $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$classId || $classId < 1) psyspace_json(['ok' => false, 'error' => 'class_required'], 400);
            $classCheck = $pdo->prepare('SELECT id FROM classes WHERE id = :id AND is_active = 1 LIMIT 1');
            $classCheck->execute(['id' => (int)$classId]);
            if (!$classCheck->fetchColumn()) psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $pdo->beginTransaction();
        try {
            if (str_starts_with($role, 'custom_')) {
                $roleInsert = $pdo->prepare('INSERT IGNORE INTO user_roles (role_code, role_name) VALUES (:code, :name)');
                $roleInsert->execute(['code' => $role, 'name' => $roleName]);
                $roleLookup = $pdo->prepare('SELECT role_code FROM user_roles WHERE role_name = :name LIMIT 1');
                $roleLookup->execute(['name' => $roleName]);
                $role = (string)$roleLookup->fetchColumn();
                if ($role === '') throw new RuntimeException('Custom role could not be created');
            }
            $stmt = $pdo->prepare('INSERT INTO users (login, password_hash, full_name, role, is_active) VALUES (:login, :password_hash, :full_name, :role, 1)');
            $stmt->execute(['login' => $login, 'password_hash' => $hash, 'full_name' => $fullName, 'role' => $role]);
        } catch (PDOException $e) {
            $pdo->rollBack();
            if ((string)$e->getCode() === '23000') psyspace_json(['ok' => false, 'error' => 'login_exists'], 409);
            throw $e;
        }
        $newId = (int)$pdo->lastInsertId();
        $menuInsert = $pdo->prepare('INSERT INTO user_sidebar_menu (user_id, menu_code) VALUES (:user_id, :menu_code)');
        foreach ($menuPages as $menuCode) {
            $menuInsert->execute(['user_id' => $newId, 'menu_code' => $menuCode]);
        }
        if ($role === 'class_teacher') {
            $permissionInsert = $pdo->prepare('INSERT INTO user_permissions (user_id, permission_code, granted_by) VALUES (:user_id, :code, :granted_by)');
            foreach (['classes.view', 'students.view', 'diagnostics.view'] as $code) {
                $permissionInsert->execute(['user_id' => $newId, 'code' => $code, 'granted_by' => (int)$admin['id']]);
            }
            $classInsert = $pdo->prepare('INSERT INTO user_class_access (user_id, class_id, granted_by) VALUES (:user_id, :class_id, :granted_by)');
            $classInsert->execute(['user_id' => $newId, 'class_id' => (int)$classId, 'granted_by' => (int)$admin['id']]);
        }
        psyspace_audit($pdo, $admin, 'user.create', 'user', $newId);
        $pdo->commit();
        psyspace_json(['ok' => true, 'user_id' => $newId, 'role' => $role], 201);
    }

    $targetId = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT);
    $action = $input['action'] ?? '';
    if (!$targetId || $targetId < 1 || !in_array($action, ['activate', 'deactivate', 'update_profile', 'set_password', 'update_sidebar_menu'], true)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }
    if ((int)$targetId === (int)$admin['id']) {
        psyspace_json(['ok' => false, 'error' => 'cannot_change_own_account'], 400);
    }
    $targetStmt = $pdo->prepare('SELECT id, role FROM users WHERE id = :id LIMIT 1');
    $targetStmt->execute(['id' => (int)$targetId]);
    $target = $targetStmt->fetch();
    if (!$target || $target['role'] === 'admin') psyspace_json(['ok' => false, 'error' => 'target_not_manageable'], 400);

    if ($action === 'update_sidebar_menu') {
        $menuPages = $input['menu_pages'] ?? null;
        if (!is_array($menuPages)) psyspace_json(['ok' => false, 'error' => 'invalid_menu'], 400);
        $cleanMenu = [];
        foreach ($menuPages as $code) {
            if (!is_string($code) || !in_array($code, psyspace_sidebar_menu_codes(), true)) {
                psyspace_json(['ok' => false, 'error' => 'invalid_menu'], 400);
            }
            $cleanMenu[] = $code;
        }
        $cleanMenu = array_values(array_unique($cleanMenu));
        if (!in_array('home', $cleanMenu, true)) $cleanMenu[] = 'home';
        $pdo->beginTransaction();
        $deleteMenu = $pdo->prepare('DELETE FROM user_sidebar_menu WHERE user_id = :id');
        $deleteMenu->execute(['id' => (int)$targetId]);
        $insertMenu = $pdo->prepare('INSERT INTO user_sidebar_menu (user_id, menu_code) VALUES (:user_id, :menu_code)');
        foreach ($cleanMenu as $code) {
            $insertMenu->execute(['user_id' => (int)$targetId, 'menu_code' => $code]);
        }
        psyspace_audit($pdo, $admin, 'user.update_sidebar_menu', 'user', (int)$targetId);
        $pdo->commit();
        psyspace_json(['ok' => true]);
    }

    if ($action === 'update_profile') {
        $fullName = trim((string)($input['full_name'] ?? ''));
        $login = trim((string)($input['login'] ?? ''));
        if ($fullName === '' || psyspace_text_length($fullName) > 200 || !preg_match('/^[A-Za-z0-9._-]{3,100}$/', $login)) {
            psyspace_json(['ok' => false, 'error' => 'invalid_user_data'], 400);
        }
        $duplicate = $pdo->prepare('SELECT id FROM users WHERE login = :login AND id <> :id LIMIT 1');
        $duplicate->execute(['login' => $login, 'id' => (int)$targetId]);
        if ($duplicate->fetchColumn()) psyspace_json(['ok' => false, 'error' => 'login_exists'], 409);
        $stmt = $pdo->prepare('UPDATE users SET full_name = :full_name, login = :login WHERE id = :id');
        $stmt->execute(['full_name' => $fullName, 'login' => $login, 'id' => (int)$targetId]);
        psyspace_audit($pdo, $admin, 'user.update_profile', 'user', (int)$targetId);
        psyspace_json(['ok' => true]);
    }
    if ($action === 'set_password') {
        $password = (string)($input['password'] ?? '');
        if (strlen($password) < 14 || strlen($password) > 4096) psyspace_json(['ok' => false, 'error' => 'invalid_password'], 400);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
        $stmt->execute(['password_hash' => $hash, 'id' => (int)$targetId]);
        psyspace_audit($pdo, $admin, 'user.set_password', 'user', (int)$targetId);
        psyspace_json(['ok' => true]);
    }

    $active = $action === 'activate' ? 1 : 0;
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('UPDATE users SET is_active = :active WHERE id = :id');
    $stmt->execute(['active' => $active, 'id' => (int)$targetId]);
    psyspace_audit($pdo, $admin, 'user.' . $action, 'user', (int)$targetId);
    $pdo->commit();
    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] User administration failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
