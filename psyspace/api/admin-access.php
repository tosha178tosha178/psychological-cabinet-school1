<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
if ($method === 'PUT') psyspace_check_same_origin();

try {
    $pdo = psyspace_db();
    $admin = psyspace_require_auth($pdo);
    if (!psyspace_is_admin($admin)) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);

    if ($method === 'GET') {
        $users = $pdo->query('SELECT id, login, full_name, role, is_active FROM users ORDER BY full_name, id')->fetchAll();
        $roles = $pdo->query('SELECT role_code AS code, role_name AS name FROM user_roles ORDER BY role_name')->fetchAll();
        $classes = $pdo->query('SELECT id, name, academic_year, is_active FROM classes ORDER BY name')->fetchAll();
        $permissions = $pdo->query('SELECT user_id, permission_code FROM user_permissions ORDER BY user_id, permission_code')->fetchAll();
        $classAccess = $pdo->query('SELECT user_id, class_id FROM user_class_access ORDER BY user_id, class_id')->fetchAll();
        $roleMenuAccess = $pdo->query('SELECT role_code, menu_code FROM role_sidebar_menu ORDER BY role_code, menu_code')->fetchAll();
        psyspace_json([
            'ok' => true,
            'users' => $users,
            'roles' => $roles,
            'classes' => $classes,
            'permission_codes' => psyspace_permission_codes(),
            'permissions' => $permissions,
            'class_access' => $classAccess,
            'role_menu_access' => $roleMenuAccess
        ]);
    }

    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    if (($input['action'] ?? '') === 'update_role_menu') {
        $roleCode = trim((string)($input['role_code'] ?? ''));
        $menuPages = $input['menu_pages'] ?? null;
        if ($roleCode === '' || !is_array($menuPages)) psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
        $roleCheck = $pdo->prepare('SELECT role_code FROM user_roles WHERE role_code = :code LIMIT 1');
        $roleCheck->execute(['code' => $roleCode]);
        if (!$roleCheck->fetchColumn()) psyspace_json(['ok' => false, 'error' => 'invalid_role'], 400);
        $cleanMenu = [];
        foreach ($menuPages as $code) {
            if (!is_string($code) || !in_array($code, psyspace_sidebar_menu_codes(), true)) psyspace_json(['ok' => false, 'error' => 'invalid_menu'], 400);
            $cleanMenu[] = $code;
        }
        $cleanMenu = array_values(array_unique($cleanMenu));
        if (!in_array('home', $cleanMenu, true)) $cleanMenu[] = 'home';
        // Keep version markers unique: the UI may already send them.
        if (!in_array('visibility-v2', $cleanMenu, true)) $cleanMenu[] = 'visibility-v2';
        if (!in_array('visibility-v3', $cleanMenu, true)) $cleanMenu[] = 'visibility-v3';
        $pdo->beginTransaction();
        $deleteMenu = $pdo->prepare('DELETE FROM role_sidebar_menu WHERE role_code = :role_code');
        $deleteMenu->execute(['role_code' => $roleCode]);
        $insertMenu = $pdo->prepare('INSERT INTO role_sidebar_menu (role_code, menu_code) VALUES (:role_code, :menu_code)');
        foreach ($cleanMenu as $code) $insertMenu->execute(['role_code' => $roleCode, 'menu_code' => $code]);
        psyspace_audit($pdo, $admin, 'role.sidebar_menu.update', 'role', null);
        $pdo->commit();
        psyspace_json(['ok' => true]);
    }

    $userId = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT);
    $permissions = $input['permissions'] ?? null;
    $classIds = $input['class_ids'] ?? null;
    if (!$userId || !is_array($permissions) || !is_array($classIds)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }

    $targetStmt = $pdo->prepare('SELECT id, role, is_active FROM users WHERE id = :id LIMIT 1');
    $targetStmt->execute(['id' => $userId]);
    $target = $targetStmt->fetch();
    if (!$target || (int)$target['is_active'] !== 1 || $target['role'] === 'admin') {
        psyspace_json(['ok' => false, 'error' => 'target_not_manageable'], 400);
    }

    $allowed = psyspace_permission_codes();
    $cleanPermissions = [];
    foreach ($permissions as $code) {
        if (!is_string($code) || !in_array($code, $allowed, true)) {
            psyspace_json(['ok' => false, 'error' => 'invalid_permission'], 400);
        }
        $cleanPermissions[] = $code;
    }
    $cleanPermissions = array_values(array_unique($cleanPermissions));
    $permissionSet = array_fill_keys($cleanPermissions, true);
    $dependencies = [
        'students.create' => ['classes.view', 'students.view'],
        'students.update' => ['students.view'],
        'students.archive' => ['students.view'],
        'contacts.view' => ['students.view'],
        'contacts.manage' => ['students.view', 'contacts.view'],
        'support.view' => ['students.view'],
        'support.manage' => ['students.view', 'support.view'],
        'imports.run' => ['classes.view', 'students.view', 'students.create'],
        'diagnostics.view' => ['classes.view', 'students.view'],
        'diagnostics.manage' => ['classes.view', 'students.view'],
    ];
    foreach ($dependencies as $permission => $required) {
        if (isset($permissionSet[$permission])) {
            foreach ($required as $dependency) {
                if (!isset($permissionSet[$dependency])) {
                    psyspace_json([
                        'ok' => false,
                        'error' => 'permission_dependency',
                        'permission' => $permission,
                        'requires' => $dependency
                    ], 400);
                }
            }
        }
    }

    $cleanClasses = [];
    foreach ($classIds as $id) {
        $value = filter_var($id, FILTER_VALIDATE_INT);
        if (!$value || $value < 1) psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        $cleanClasses[] = (int)$value;
    }
    $cleanClasses = array_values(array_unique($cleanClasses));

    if ($cleanClasses) {
        $marks = implode(',', array_fill(0, count($cleanClasses), '?'));
        $check = $pdo->prepare("SELECT id, is_active FROM classes WHERE id IN ($marks)");
        $check->execute($cleanClasses);
        $classRows = $check->fetchAll();
        $knownClasses = [];
        foreach ($classRows as $row) {
            $knownClasses[(int)$row['id']] = (int)$row['is_active'] === 1;
        }
        $inactiveStmt = $pdo->prepare(
            'SELECT uca.class_id
             FROM user_class_access uca
             INNER JOIN classes c ON c.id = uca.class_id
             WHERE uca.user_id = :user_id AND c.is_active = 0'
        );
        $inactiveStmt->execute(['user_id' => (int)$userId]);
        $previouslyAssignedInactive = array_map('intval', $inactiveStmt->fetchAll(PDO::FETCH_COLUMN));
        foreach ($cleanClasses as $classId) {
            if (!array_key_exists($classId, $knownClasses) ||
                (!$knownClasses[$classId] && !in_array($classId, $previouslyAssignedInactive, true))) {
                psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
            }
        }
    }

    $pdo->beginTransaction();
    $stmt = $pdo->prepare('DELETE FROM user_permissions WHERE user_id = :id');
    $stmt->execute(['id' => $userId]);
    $insert = $pdo->prepare('INSERT INTO user_permissions (user_id, permission_code, granted_by) VALUES (:user_id, :code, :granted_by)');
    foreach ($cleanPermissions as $code) {
        $insert->execute(['user_id' => $userId, 'code' => $code, 'granted_by' => (int)$admin['id']]);
    }

    $stmt = $pdo->prepare('DELETE FROM user_class_access WHERE user_id = :id');
    $stmt->execute(['id' => $userId]);
    $insert = $pdo->prepare('INSERT INTO user_class_access (user_id, class_id, granted_by) VALUES (:user_id, :class_id, :granted_by)');
    foreach ($cleanClasses as $classId) {
        $insert->execute(['user_id' => $userId, 'class_id' => $classId, 'granted_by' => (int)$admin['id']]);
    }
    psyspace_audit($pdo, $admin, 'access.update', 'user', (int)$userId);
    $pdo->commit();
    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Access management failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
