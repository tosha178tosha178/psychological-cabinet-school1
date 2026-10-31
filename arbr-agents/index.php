<?php
declare(strict_types=1);

/*
 * ARBR Agent Hub
 *
 * Авторизация, профили и создание сотрудников директором.
 * Существующий index.html остаётся основным интерфейсом.
 */

require_once __DIR__ . '/config.php';

arbr_start_session();

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];

function arbrIndexJson(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

function arbrCheckCsrf(array $input): void
{
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    $provided = (string) ($input['csrf'] ?? '');

    if (
        $expected === '' ||
        $provided === '' ||
        !hash_equals($expected, $provided)
    ) {
        arbrIndexJson([
            'ok' => false,
            'error' => 'Проверка безопасности не пройдена. Обнови страницу.',
        ], 403);
    }
}

try {
    $db = arbr_db();

    /*
     * Загружаем текущего пользователя и его административные права.
     */
    $auth = $db->prepare(
        "SELECT
            u.id,
            u.username,
            u.email,
            u.display_name,
            u.role,
            u.status,
            a.admin_role,
            a.permissions
         FROM arbr_users u
         LEFT JOIN arbr_admins a ON a.user_id = u.id
         WHERE u.id = :id
         LIMIT 1"
    );

    $auth->execute(['id' => $userId]);
    $currentUser = $auth->fetch(PDO::FETCH_ASSOC);

    if (
        !$currentUser ||
        (string) $currentUser['status'] !== 'active'
    ) {
        $_SESSION = [];
        session_destroy();

        header('Location: login.php');
        exit;
    }

    $role = (string) $currentUser['role'];
    $adminRole = (string) ($currentUser['admin_role'] ?? '');

    /*
     * Директор и администратор обязаны иметь запись
     * в arbr_admins.
     */
    if (
        in_array($role, ['director', 'admin'], true) &&
        $adminRole === ''
    ) {
        $_SESSION = [];
        session_destroy();

        header('Location: login.php');
        exit;
    }

    if (!in_array($role, ['director', 'admin', 'employee', 'tester', 'marketer', 'it', 'accountant'], true)) {
        $_SESSION = [];
        session_destroy();

        header('Location: login.php');
        exit;
    }

    /*
     * Декодируем административные права.
     */
    $permissions = $currentUser['permissions'] ?? [];

    if (is_string($permissions)) {
        $decoded = json_decode($permissions, true);
        $permissions = is_array($decoded) ? $decoded : [];
    }

    if (!is_array($permissions)) {
        $permissions = [];
    }

    /*
     * Синхронизируем сессию.
     */
    $_SESSION['role'] = $role;
    $_SESSION['admin_role'] = $adminRole;
    $_SESSION['permissions'] = $permissions;
    $_SESSION['display_name'] =
        (string) ($currentUser['display_name'] ?? '');

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    /*
     * GET: данные собственного профиля и список сотрудников.
     */
    if (
        $_SERVER['REQUEST_METHOD'] === 'GET' &&
        ($_GET['action'] ?? '') === 'profile_data'
    ) {
        $balanceStmt = $db->prepare(
            'SELECT amount, currency, updated_at
             FROM arbr_balances
             WHERE user_id = :user_id
             ORDER BY id DESC
             LIMIT 1'
        );

        $balanceStmt->execute(['user_id' => $userId]);
        $balance = $balanceStmt->fetch(PDO::FETCH_ASSOC);

        $employees = $db->query(
            "SELECT id, username, display_name, role, status
             FROM arbr_users
             WHERE status = 'active'
             ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($employees as &$employee) {
            $employee['id'] = (int) $employee['id'];
        }
        unset($employee);

        arbrIndexJson([
            'ok' => true,
            'csrf' => (string) $_SESSION['csrf_token'],

            'user' => [
                'id' => (int) $currentUser['id'],
                'username' => (string) $currentUser['username'],
                'email' => (string) ($currentUser['email'] ?? ''),
                'display_name' =>
                    (string) ($currentUser['display_name'] ?? ''),
                'role' => $role,
                'status' => (string) $currentUser['status'],
                'admin_role' => $adminRole,
                'permissions' => $permissions,

                'balance' => $balance ? [
                    'amount' => $balance['amount'],
                    'currency' => $balance['currency'],
                    'updated_at' => $balance['updated_at'],
                ] : null,
            ],

            'employees' => $employees,
        ]);
    }

    /*
     * POST: создание учётной записи сотрудника.
     *
     * Только директор.
     * Роль и статус задаются сервером.
     * Пароль сохраняется только в виде хеша.
     */
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST' &&
        ($_GET['action'] ?? '') === 'create_employee'
    ) {
        if ($role !== 'director') {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Создавать сотрудников может только директор.',
            ], 403);
        }

        $raw = file_get_contents('php://input');
        $input = json_decode($raw ?: '', true);

        if (!is_array($input)) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Некорректный запрос.',
            ], 400);
        }

        arbrCheckCsrf($input);

        $username = trim((string) ($input['username'] ?? ''));
        $displayName = trim((string) ($input['display_name'] ?? ''));
        $password = (string) ($input['password'] ?? '');

        if (
            !preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)
        ) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Логин: от 3 до 64 символов. Допустимы латинские буквы, цифры, точка, дефис и подчёркивание.',
            ], 400);
        }

        if (
            $displayName === '' ||
            mb_strlen($displayName, 'UTF-8') > 190
        ) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Укажи имя сотрудника длиной от 1 до 190 символов.',
            ], 400);
        }

        if (strlen($password) < 12 || strlen($password) > 1024) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Пароль должен содержать не менее 12 символов.',
            ], 400);
        }

        /*
         * Проверяем существование логина до вставки.
         */
        $duplicate = $db->prepare(
            'SELECT id
             FROM arbr_users
             WHERE username = :username
             LIMIT 1'
        );

        $duplicate->execute(['username' => $username]);

        if ($duplicate->fetch(PDO::FETCH_ASSOC)) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Такой логин уже занят. Выбери другой.',
            ], 409);
        }

        /*
         * Проверяем фактические настройки email в БД.
         * Не подставляем выдуманный адрес сотрудника.
         */
        $columnStmt = $db->prepare(
            'SELECT IS_NULLABLE, COLUMN_DEFAULT
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table_name
               AND COLUMN_NAME = :column_name
             LIMIT 1'
        );

        $columnStmt->execute([
            'table_name' => 'arbr_users',
            'column_name' => 'email',
        ]);

        $emailColumn = $columnStmt->fetch(PDO::FETCH_ASSOC);

        if (!$emailColumn) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Не удалось определить настройки поля email в таблице arbr_users.',
            ], 500);
        }

        $emailNullable =
            strtoupper((string) $emailColumn['IS_NULLABLE']) === 'YES';

        $emailHasDefault =
            $emailColumn['COLUMN_DEFAULT'] !== null;

        if (!$emailNullable && !$emailHasDefault) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'В базе данных поле email обязательно. Для создания сотрудника без email необходимо разрешить NULL для этого поля либо изменить схему БД.',
            ], 422);
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        if ($passwordHash === false) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Не удалось безопасно обработать пароль.',
            ], 500);
        }

        try {
            $db->beginTransaction();

            /*
             * Если email допускает NULL, записываем NULL.
             * Если у поля есть значение по умолчанию,
             * не включаем email в INSERT.
             */
            if ($emailNullable) {
                $insert = $db->prepare(
                    "INSERT INTO arbr_users
                        (username, email, password_hash, display_name, role, status)
                     VALUES
                        (:username, NULL, :password_hash, :display_name, 'employee', 'active')"
                );

                $insert->execute([
                    'username' => $username,
                    'password_hash' => $passwordHash,
                    'display_name' => $displayName,
                ]);
            } else {
                $insert = $db->prepare(
                    "INSERT INTO arbr_users
                        (username, password_hash, display_name, role, status)
                     VALUES
                        (:username, :password_hash, :display_name, 'employee', 'active')"
                );

                $insert->execute([
                    'username' => $username,
                    'password_hash' => $passwordHash,
                    'display_name' => $displayName,
                ]);
            }

            $newUserId = (int) $db->lastInsertId();

            $db->commit();

            arbrIndexJson([
                'ok' => true,
                'message' => 'Учётная запись сотрудника создана.',
                'employee' => [
                    'id' => $newUserId,
                    'username' => $username,
                    'display_name' => $displayName,
                    'role' => 'employee',
                    'status' => 'active',
                ],
            ], 201);

        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            /*
             * В том числе обрабатываем гонку при одновременном
             * создании одинакового логина или ограничение БД.
             */
            if ($e instanceof PDOException && $e->getCode() === '23000') {
                arbrIndexJson([
                    'ok' => false,
                    'error' => 'Логин уже существует или нарушено ограничение уникальности базы данных. Проверь данные и попробуй другой логин.',
                ], 409);
            }

            throw $e;
        }
    }

    /*
     * POST: изменение собственного отображаемого имени.
     */
    if (
        $_SERVER['REQUEST_METHOD'] === 'POST' &&
        ($_GET['action'] ?? '') === 'profile_update'
    ) {
        $raw = file_get_contents('php://input');
        $input = json_decode($raw ?: '', true);

        if (!is_array($input)) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Некорректный запрос.',
            ], 400);
        }

        arbrCheckCsrf($input);

        $displayName = trim(
            (string) ($input['display_name'] ?? '')
        );

        if (
            $displayName === '' ||
            mb_strlen($displayName, 'UTF-8') > 190
        ) {
            arbrIndexJson([
                'ok' => false,
                'error' => 'Имя должно содержать от 1 до 190 символов.',
            ], 400);
        }

        $update = $db->prepare(
            'UPDATE arbr_users
             SET display_name = :display_name,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );

        $update->execute([
            'display_name' => $displayName,
            'id' => $userId,
        ]);

        $_SESSION['display_name'] = $displayName;

        arbrIndexJson([
            'ok' => true,
            'display_name' => $displayName,
        ]);
    }

} catch (Throwable $e) {
    error_log(
        'ARBR Agent Hub index error: ' . $e->getMessage()
    );

    if (
        isset($_GET['action']) &&
        in_array(
            $_GET['action'],
            ['profile_data', 'profile_update', 'create_employee'],
            true
        )
    ) {
        arbrIndexJson([
            'ok' => false,
            'error' => 'Ошибка сервера при загрузке или сохранении данных.',
        ], 500);
    }

    http_response_code(500);
    exit(
        'Не удалось подготовить панель ARBR. Проверь журнал ошибок PHP.'
    );
}

/*
 * Выдаём исходный интерфейс без дополнительных панелей
 * и без дублирующей аватарки.
 */
$htmlFile = __DIR__ . '/index.html';

if (!is_file($htmlFile) || !is_readable($htmlFile)) {
    http_response_code(500);
    exit('Не найден index.html в папке /arbr-agents/.');
}

$html = file_get_contents($htmlFile);

if ($html === false) {
    http_response_code(500);
    exit('Не удалось прочитать index.html.');
}

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');

echo $html;
