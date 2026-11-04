<?php
declare(strict_types=1);

require_once __DIR__ . '/../_init.php';
require_once __DIR__ . '/../permissions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true)) {
    header('Allow: GET, PUT');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

if ($method === 'PUT') {
    psyspace_check_same_origin();
}

try {
    $pdo = psyspace_db();
    $admin = psyspace_require_auth($pdo);

    if (!psyspace_is_admin($admin)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }

    if ($method === 'GET') {
        $users = $pdo->query(
            'SELECT id, login, full_name, role, is_active
             FROM users
             ORDER BY full_name, id'
        )->fetchAll();

        $classes = $pdo->query(
            'SELECT id, name, academic_year, is_active
             FROM classes
             ORDER BY name'
        )->fetchAll();

        $permissions = $pdo->query(
            'SELECT user_id, permission_code
             FROM user_permissions
             ORDER BY user_id, permission_code'
        )->fetchAll();

        $classAccess = $pdo->query(
            'SELECT user_id, class_id
             FROM user_class_access
             ORDER BY user_id, class_id'
        )->fetchAll();

        psyspace_json([
            'ok' => true,
            'users' => $users,
            'classes' => $classes,
            'permission_codes' => psyspace_permission_codes(),
            'permissions' => $permissions,
            'class_access' => $classAccess,
        ]);
    }

    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $userId = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT);
    $permissions = $input['permissions'] ?? null;
    $classIds = $input['class_ids'] ?? null;

    if (!$userId || !is_array($permissions) || !is_array($classIds)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }

    $targetStmt = $pdo->prepare(
        'SELECT id, role, is_active FROM users WHERE id = :id LIMIT 1'
    );
    $targetStmt->execute(['id' => $userId]);
    $target = $targetStmt->fetch();

    if (!$target || (int)$target['is_active'] !== 1 || $target['role'] === 'admin') {
        psyspace_json(['ok' => false, 'error' => 'target_not_manageable'], 400);
    }

    $allowedPermissions = psyspace_permission_codes();
    $permissions = array_values(array_unique(array_filter(
        $permissions,
        static fn($code) => is_string($code) && in_array($code, $allowedPermissions, true)
    )));
    if (count($permissions) !== count(array_unique($input['permissions']))) {
        psyspace_json(['ok' => false, 'error' => 'invalid_permission'], 400);
    }

    $normalizedClassIds = [];
    foreach ($classIds as $id) {
        $value = filter_var($id, FILTER_VALIDATE_INT);
        if (!$value || $value < 1) {
            psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        }
        $normalizedClassIds[] = (int)$value;
    }
    $normalizedClassIds = array_values(array_unique($normalizedClassIds));

    if ($normalizedClassIds !== []) {
        $placeholders = implode(',', array_fill(0, count($normalizedClassIds), '?'));
        $check = $pdo->prepare(
            "SELECT id FROM classes WHERE is_active = 1 AND id IN ($placeholders)"
        );
        $check->execute($normalizedClassIds);
        $found = array_map('intval', $check->fetchAll(PDO::FETCH_COLUMN));
        sort($found);
        $expected = $normalizedClassIds;
        sort($expected);
        if ($found !== $expected) {
            psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        }
    }

    $pdo->beginTransaction();

    $deletePermissions = $pdo->prepare('DELETE FROM user_permissions WHERE user_id = :id');
    $deletePermissions->execute(['id' => $userId]);

    $insertPermission = $pdo->prepare(
        'INSERT INTO user_permissions (user_id, permission_code, granted_by)
         VALUES (:user_id, :permission_code, :granted_by)'
    );
    foreach ($permissions as $code) {
        $insertPermission->execute([
            'user_id' => $userId,
            'permission_code' => $code,
            'granted_by' => (int)$admin['id'],
        ]);
    }

    $deleteClasses = $pdo->prepare('DELETE FROM user_class_access WHERE user_id = :id');
    $deleteClasses->execute(['id' => $userId]);

    $insertClass = $pdo->prepare(
        'INSERT INTO user_class_access (user_id, class_id, granted_by)
         VALUES (:user_id, :class_id, :granted_by)'
    );
    foreach ($normalizedClassIds as $classId) {
        $insertClass->execute([
            'user_id' => $userId,
            'class_id' => $classId,
            'granted_by' => (int)$admin['id'],
        ]);
    }

    psyspace_audit($pdo, $admin, 'access.update', 'user', (int)$userId);
    $pdo->commit();

    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[PsySpace] Access management failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
