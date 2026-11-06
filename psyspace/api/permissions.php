<?php
declare(strict_types=1);

/**
 * Серверная проверка индивидуальных разрешений и доступа к классам PsySpace.
 *
 * Подключать после api/_init.php.
 * Все проверки выполняются по текущему состоянию БД на каждом запросе.
 */

function psyspace_text_length(string $value): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }
    $count = preg_match_all('/./us', $value);
    return $count === false ? PHP_INT_MAX : $count;
}

function psyspace_permission_codes(): array
{
    return [
        'classes.view',
        'students.view',
        'students.create',
        'students.update',
        'students.archive',
        'contacts.view',
        'contacts.manage',
        'support.view',
        'support.manage',
        'imports.run',
        'audit.view',
        'diagnostics.view',
        'diagnostics.manage',
    ];
}

function psyspace_is_admin(array $user): bool
{
    return isset($user['role']) && $user['role'] === 'admin';
}

/**
 * Проверяет наличие известного разрешения.
 * Администратор имеет полный доступ автоматически.
 */
function psyspace_user_has_permission(PDO $pdo, array $user, string $permissionCode): bool
{
    if (!in_array($permissionCode, psyspace_permission_codes(), true)) {
        return false;
    }

    if (psyspace_is_admin($user)) {
        return true;
    }

    // Психолог видит все классы и связанные с ними данные.
    // Управляющие разрешения (создание, изменение, импорт и т. п.)
    // по-прежнему выдаются отдельно через user_permissions.
    if (($user['role'] ?? '') === 'psychologist'
        && in_array($permissionCode, ['classes.view', 'students.view', 'contacts.view', 'support.view', 'diagnostics.view'], true)
    ) {
        return true;
    }

    if (($user['role'] ?? '') === 'class_teacher') {
        if (!in_array($permissionCode, ['classes.view', 'students.view', 'diagnostics.view', 'support.view'], true)) {
            return false;
        }
        // Fail closed: no class-teacher permission is valid unless exactly one
        // class is assigned. This also protects list endpoints without class_id.
        $assignedCount = $pdo->prepare('SELECT COUNT(*) FROM user_class_access WHERE user_id = :user_id');
        $assignedCount->execute(['user_id' => (int)$user['id']]);
        if ((int)$assignedCount->fetchColumn() !== 1) {
            return false;
        }
        if ($permissionCode === 'support.view') {
            return true;
        }
    }

    $stmt = $pdo->prepare(
        'SELECT 1
         FROM user_permissions
         WHERE user_id = :user_id
           AND permission_code = :permission_code
         LIMIT 1'
    );
    $stmt->execute([
        'user_id' => (int)$user['id'],
        'permission_code' => $permissionCode,
    ]);

    return (bool)$stmt->fetchColumn();
}

/**
 * Завершает запрос, если у пользователя нет указанного разрешения.
 */
function psyspace_require_permission(PDO $pdo, array $user, string $permissionCode): void
{
    if (!psyspace_user_has_permission($pdo, $user, $permissionCode)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
}

/**
 * Проверяет доступ к активному классу.
 */
function psyspace_user_has_class_access(PDO $pdo, array $user, int $classId): bool
{
    if ($classId < 1) {
        return false;
    }

    if (psyspace_is_admin($user) || ($user['role'] ?? '') === 'psychologist') {
        $stmt = $pdo->prepare(
            'SELECT 1
             FROM classes
             WHERE id = :class_id
               AND is_active = 1
             LIMIT 1'
        );
        $stmt->execute(['class_id' => $classId]);
        return (bool)$stmt->fetchColumn();
    }

    if (($user['role'] ?? '') === 'class_teacher') {
        $assignedCount = $pdo->prepare('SELECT COUNT(*) FROM user_class_access WHERE user_id = :user_id');
        $assignedCount->execute(['user_id' => (int)$user['id']]);
        if ((int)$assignedCount->fetchColumn() !== 1) {
            return false;
        }
    }

    $stmt = $pdo->prepare(
        'SELECT 1
         FROM user_class_access uca
         INNER JOIN classes c ON c.id = uca.class_id
         WHERE uca.user_id = :user_id
           AND uca.class_id = :class_id
           AND c.is_active = 1
         LIMIT 1'
    );
    $stmt->execute([
        'user_id' => (int)$user['id'],
        'class_id' => $classId,
    ]);

    return (bool)$stmt->fetchColumn();
}

function psyspace_require_class_access(PDO $pdo, array $user, int $classId): void
{
    if (!psyspace_user_has_class_access($pdo, $user, $classId)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
}

/**
 * Возвращает текущий класс учащегося.
 * null означает, что учащийся не найден либо у него нет ровно одной
 * текущей записи истории классов.
 */
function psyspace_student_current_class_id(PDO $pdo, int $studentId): ?int
{
    if ($studentId < 1) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT h.class_id
         FROM student_class_history h
         INNER JOIN students s ON s.id = h.student_id AND s.is_active = 1
         INNER JOIN classes c ON c.id = h.class_id AND c.is_active = 1
         WHERE h.student_id = :student_id
           AND h.end_date IS NULL
         ORDER BY h.id
         LIMIT 2'
    );
    $stmt->execute(['student_id' => $studentId]);
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (count($rows) !== 1) {
        return null;
    }

    return (int)$rows[0];
}

/**
 * Проверяет доступ к учащемуся по его единственному текущему классу.
 * Для администратора также проверяет существование учащегося и текущей записи.
 */
function psyspace_user_has_student_access(PDO $pdo, array $user, int $studentId): bool
{
    $classId = psyspace_student_current_class_id($pdo, $studentId);

    if ($classId === null) {
        return false;
    }

    return psyspace_user_has_class_access($pdo, $user, $classId);
}

function psyspace_require_student_access(PDO $pdo, array $user, int $studentId): void
{
    if (!psyspace_user_has_student_access($pdo, $user, $studentId)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
}

/**
 * Для изменяющих запросов используем CSRF-токен только из заголовка,
 * чтобы тело JSON можно было безопасно прочитать ровно один раз.
 */
function psyspace_require_csrf_header(): void
{
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $known = $_SESSION['psyspace_csrf'] ?? '';

    if (
        !is_string($provided)
        || !is_string($known)
        || $known === ''
        || !hash_equals($known, $provided)
    ) {
        psyspace_json(['ok' => false, 'error' => 'csrf_failed'], 403);
    }
}

/**
 * Журнал не содержит ФИО, контактов, заметок или содержимого сопровождения.
 */
function psyspace_audit(PDO $pdo, array $user, string $action, string $entityType, ?int $entityId = null): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_log (user_id, action, entity_type, entity_id)
         VALUES (:user_id, :action, :entity_type, :entity_id)'
    );
    $stmt->execute([
        'user_id' => (int)$user['id'],
        'action' => $action,
        'entity_type' => $entityType,
        'entity_id' => $entityId,
    ]);
}
