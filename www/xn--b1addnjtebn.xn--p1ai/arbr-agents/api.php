<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
arbr_start_session();

header('Content-Type: application/json; charset=utf-8');
// API responses contain session-specific data and must never be cached.
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

function apiResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function apiInput(): array
{
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }

    $data = json_decode($raw, true);

    if (!is_array($data)) {
        apiResponse(['ok' => false, 'error' => 'Некорректный JSON.'], 400);
    }

    return $data;
}

function apiId(mixed $value): ?int
{
    if ($value === null || $value === '') {
        return null;
    }

    if (filter_var($value, FILTER_VALIDATE_INT) === false) {
        return null;
    }

    $id = (int)$value;
    return $id > 0 ? $id : null;
}

function apiText(mixed $value, int $max = 10000): string
{
    if (!is_scalar($value)) {
        return '';
    }

    $value = trim((string)$value);

    return function_exists('mb_substr')
        ? mb_substr($value, 0, $max)
        : substr($value, 0, $max);
}

function apiJsonValue(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }

    return json_encode(
        $value,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
}

function apiDecodeRows(array $rows, array $fields = []): array
{
    foreach ($rows as &$row) {
        foreach ($fields as $field) {
            if (!isset($row[$field]) || !is_string($row[$field])) {
                continue;
            }

            $decoded = json_decode($row[$field], true);

            if (json_last_error() === JSON_ERROR_NONE) {
                $row[$field] = $decoded;
            }
        }
    }

    unset($row);
    return $rows;
}

define('ARBR_AGENT_HUB_API', true);
require_once __DIR__ . '/task-workspace-api.php';
require_once __DIR__ . '/management-reports-api.php';

function apiUser(PDO $db): array
{
    if (empty($_SESSION['user_id'])) {
        apiResponse([
            'ok' => false,
            'error' => 'Необходима авторизация.',
        ], 401);
    }

    $stmt = $db->prepare(
        'SELECT
            u.id, u.username, u.email, u.display_name,
            u.role, u.status, u.created_at, u.last_login_at,
            a.admin_role, a.permissions
         FROM arbr_users u
         LEFT JOIN arbr_admins a ON a.user_id = u.id
         WHERE u.id = :id
         LIMIT 1'
    );

    $stmt->execute([':id' => (int)$_SESSION['user_id']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || $user['status'] !== 'active') {
        apiResponse([
            'ok' => false,
            'error' => 'Учётная запись неактивна или не найдена.',
        ], 403);
    }

    $permissions = $user['permissions'] ?? null;

    if (is_string($permissions)) {
        $permissions = json_decode($permissions, true);
    }

    $user['permissions'] = is_array($permissions) ? $permissions : [];
    $user['id'] = (int)$user['id'];

    return $user;
}

function apiIsDirector(array $user): bool
{
    return strtolower((string)($user['role'] ?? '')) === 'director'
        || strtolower((string)($user['admin_role'] ?? '')) === 'director';
}

function apiIsAdmin(array $user): bool
{
    return apiIsDirector($user)
        || strtolower((string)($user['admin_role'] ?? '')) === 'admin';
}

function apiIsTeamMember(array $user): bool
{
    return in_array(
        strtolower((string)($user['role'] ?? '')),
        ['employee', 'tester', 'marketer', 'it', 'accountant'],
        true
    );
}

function apiRequireDirector(array $user): void
{
    if (!apiIsDirector($user)) {
        apiResponse([
            'ok' => false,
            'error' => 'Это действие доступно только директору ARBR.',
        ], 403);
    }
}

function apiRequirePermission(array $user, string $permission): void
{
    if (apiIsAdmin($user)) {
        return;
    }

    $permissions = $user['permissions'] ?? [];

    if (
        in_array('*', $permissions, true)
        || in_array($permission, $permissions, true)
        || !empty($permissions[$permission])
    ) {
        return;
    }

    apiResponse([
        'ok' => false,
        'error' => 'Недостаточно прав.',
    ], 403);
}

function apiRequireCsrf(array $input): void
{
    $provided = (string)(
        $input['csrf']
        ?? $_SERVER['HTTP_X_CSRF_TOKEN']
        ?? ''
    );

    $expected = (string)($_SESSION['csrf_token'] ?? '');

    if (
        $provided === ''
        || $expected === ''
        || !hash_equals($expected, $provided)
    ) {
        apiResponse([
            'ok' => false,
            'error' => 'Проверка безопасности не пройдена. Обновите страницу.',
        ], 403);
    }
}

function apiHistory(
    PDO $db,
    int $taskId,
    ?int $actorId,
    string $action,
    mixed $oldData = null,
    mixed $newData = null
): void {
    $stmt = $db->prepare(
        'INSERT INTO arbr_task_history
            (task_id, actor_user_id, action, old_data, new_data)
         VALUES
            (:task_id, :actor_id, :action, :old_data, :new_data)'
    );

    $stmt->execute([
        ':task_id' => $taskId,
        ':actor_id' => $actorId,
        ':action' => $action,
        ':old_data' => apiJsonValue($oldData),
        ':new_data' => apiJsonValue($newData),
    ]);
}

function apiGetAgent(PDO $db, int $id): ?array
{
    $stmt = $db->prepare(
        'SELECT
            id, agent_key, name, role, description, status,
            icon, color, is_builtin, position_x, position_y, metadata
         FROM arbr_agents
         WHERE id = :id
         LIMIT 1'
    );

    $stmt->execute([':id' => $id]);
    $agent = $stmt->fetch(PDO::FETCH_ASSOC);

    return $agent ?: null;
}

function apiCanClaimForAgent(array $user, array $agent): bool
{
    if (apiIsDirector($user)) {
        return true;
    }

    if (!apiIsTeamMember($user)) {
        return false;
    }

    return in_array(
        strtolower((string)($agent['agent_key'] ?? '')),
        ['technical', 'community', 'finance'],
        true
    );
}

function apiGetTask(PDO $db, int $taskId, bool $lock = false): ?array
{
    $sql = 'SELECT * FROM arbr_tasks WHERE id = :id LIMIT 1';

    if ($lock) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $db->prepare($sql);
    $stmt->execute([':id' => $taskId]);

    $task = $stmt->fetch(PDO::FETCH_ASSOC);
    return $task ?: null;
}

function apiGetAssignment(PDO $db, int $taskId, bool $lock = false): ?array
{
    $sql = 'SELECT
                task_id, assigned_user_id, assigned_at, updated_at
            FROM arbr_task_assignments
            WHERE task_id = :task_id
            LIMIT 1';

    if ($lock) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $db->prepare($sql);
    $stmt->execute([':task_id' => $taskId]);

    $assignment = $stmt->fetch(PDO::FETCH_ASSOC);
    return $assignment ?: null;
}

function apiValidateUserAgentConnection(
    PDO $db,
    array $user,
    int $agentId
): array {
    $agent = apiGetAgent($db, $agentId);

    if (!$agent) {
        apiResponse([
            'ok' => false,
            'error' => 'Агент не найден.',
        ], 404);
    }

    if ((int)$agent['is_builtin'] !== 1) {
        apiResponse([
            'ok' => false,
            'error' => 'Можно подключаться только к встроенным агентам ARBR.',
        ], 403);
    }

    $key = strtolower((string)$agent['agent_key']);
    $allowed = ['technical', 'community', 'finance'];

    if (apiIsDirector($user)) {
        $allowed[] = 'coordinator';
    } elseif (!apiIsTeamMember($user)) {
        apiResponse([
            'ok' => false,
            'error' => 'Недостаточно прав.',
        ], 403);
    }

    if (!in_array($key, $allowed, true)) {
        apiResponse([
            'ok' => false,
            'error' => 'Для вашей роли подключение к этому агенту недоступно.',
        ], 403);
    }

    if (!apiIsDirector($user)) {
        $stmt = $db->prepare(
            'SELECT COUNT(*)
             FROM arbr_tasks
             WHERE assigned_agent_id = :agent_id
               AND status = "new"'
        );

        $stmt->execute([':agent_id' => $agentId]);

        if ((int)$stmt->fetchColumn() < 1) {
            apiResponse([
                'ok' => false,
                'error' => 'У агента пока нет новых задач.',
            ], 409);
        }
    }

    return $agent;
}

function apiCreateUserAgentLink(
    PDO $db,
    int $userId,
    int $agentId
): void {
    $stmt = $db->prepare(
        'INSERT IGNORE INTO arbr_user_agent_links
            (user_id, agent_id, created_by)
         VALUES
            (:user_id, :agent_id, :created_by)'
    );

    $stmt->execute([
        ':user_id' => $userId,
        ':agent_id' => $agentId,
        ':created_by' => $userId,
    ]);
}

function apiReleaseUserAgentLink(
    PDO $db,
    int $userId,
    ?int $agentId
): void {
    if (!$agentId) {
        return;
    }

    // Keep the person-agent edge while another active task for
    // the same agent is still assigned to this user.
    $activeStmt = $db->prepare(
        'SELECT COUNT(*)
         FROM arbr_task_assignments aa
         INNER JOIN arbr_tasks t ON t.id = aa.task_id
         WHERE aa.assigned_user_id = :user_id
           AND t.assigned_agent_id = :agent_id
           AND t.status IN ("work", "review")'
    );

    $activeStmt->execute([
        ':user_id' => $userId,
        ':agent_id' => $agentId,
    ]);

    if ((int)$activeStmt->fetchColumn() > 0) {
        return;
    }

    $stmt = $db->prepare(
        'DELETE FROM arbr_user_agent_links
         WHERE user_id = :user_id
           AND agent_id = :agent_id'
    );

    $stmt->execute([
        ':user_id' => $userId,
        ':agent_id' => $agentId,
    ]);
}

/**
 * Собирает статистику одного участника.
 *
 * Активные задачи считаются по текущим назначениям.
 * Завершённые — по одобренным результатам, отправленным участником.
 */
function apiGetPersonStats(PDO $db, int $userId): array
{
    $stmt = $db->prepare(
        'SELECT COUNT(*)
         FROM arbr_task_assignments aa
         INNER JOIN arbr_tasks t ON t.id = aa.task_id
         WHERE aa.assigned_user_id = :user_id
           AND t.status IN ("work", "review")'
    );

    $stmt->execute([':user_id' => $userId]);
    $activeTasks = (int)$stmt->fetchColumn();

    $stmt = $db->prepare(
        'SELECT COUNT(DISTINCT r.task_id)
         FROM arbr_task_results r
         WHERE r.submitted_by = :user_id
           AND r.status = "approved"'
    );

    $stmt->execute([':user_id' => $userId]);
    $completedTasks = (int)$stmt->fetchColumn();

    $stmt = $db->prepare(
        'SELECT
            t.id, t.task_key, t.title, t.status,
            t.priority, t.due_at, t.assigned_agent_id,
            a.name AS agent_name
         FROM arbr_task_assignments aa
         INNER JOIN arbr_tasks t ON t.id = aa.task_id
         LEFT JOIN arbr_agents a ON a.id = t.assigned_agent_id
         WHERE aa.assigned_user_id = :user_id
           AND t.status IN ("work", "review")
         ORDER BY aa.assigned_at DESC, t.id DESC
         LIMIT 1'
    );

    $stmt->execute([':user_id' => $userId]);
    $currentTask = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    return [
        'active_tasks_count' => $activeTasks,
        'completed_tasks_count' => $completedTasks,
        'current_task' => $currentTask,
    ];
}
function apiEnsureUserPreferencesTable(PDO $db): void
{
    $db->exec(
        'CREATE TABLE IF NOT EXISTS arbr_user_preferences (
            user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            profile_emoji VARCHAR(16) NOT NULL DEFAULT "🌳",
            profile_bio TEXT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $bioColumn = $db->query(
        "SHOW COLUMNS FROM arbr_user_preferences LIKE 'profile_bio'"
    )->fetch(PDO::FETCH_ASSOC);

    if (!$bioColumn) {
        $db->exec(
            'ALTER TABLE arbr_user_preferences
             ADD COLUMN profile_bio TEXT NULL AFTER profile_emoji'
        );
    }

    $walletColumn = $db->query(
        "SHOW COLUMNS FROM arbr_user_preferences LIKE 'wallet_address'"
    )->fetch(PDO::FETCH_ASSOC);

    if (!$walletColumn) {
        $db->exec(
            'ALTER TABLE arbr_user_preferences
             ADD COLUMN wallet_address VARCHAR(42) NULL AFTER profile_bio'
        );
    }
}

function apiEnsurePasswordResetRequestsTable(PDO $db): void
{
    $db->exec(
        'CREATE TABLE IF NOT EXISTS arbr_password_reset_requests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NULL,
            username_requested VARCHAR(64) NOT NULL,
            request_note VARCHAR(500) NULL,
            status VARCHAR(20) NOT NULL DEFAULT "pending",
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            resolved_by BIGINT UNSIGNED NULL,
            resolved_at TIMESTAMP NULL DEFAULT NULL,
            INDEX idx_arbr_password_reset_status (status, created_at),
            INDEX idx_arbr_password_reset_user (user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function apiEnsureBalanceTransactionsTable(PDO $db): void
{
    /*
     * Совместимая схема истории балансов Agent Hub.
     * IF NOT EXISTS сохраняет уже существующие записи и структуру таблицы.
     */
    $db->exec(
        'CREATE TABLE IF NOT EXISTS arbr_balance_transactions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            balance_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            amount DECIMAL(18,4) NOT NULL,
            transaction_type VARCHAR(50) NOT NULL,
            description TEXT NULL,
            reference_key VARCHAR(190) NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_transactions_balance_date (balance_id, created_at),
            INDEX idx_transactions_user_date (user_id, created_at),
            INDEX idx_transactions_creator (created_by)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function apiBootstrap(PDO $db, array $user): never
{
    apiEnsureUserPreferencesTable($db);
    $isDirector = apiIsDirector($user);
    $isManager = apiIsAdmin($user);
    $passwordResetRequests = [];

    if ($isDirector) {
        apiEnsurePasswordResetRequestsTable($db);
        $passwordResetRequests = $db->query(
            'SELECT
                r.id, r.user_id, r.username_requested, r.request_note,
                r.status, r.created_at,
                u.display_name, u.role
             FROM arbr_password_reset_requests r
             LEFT JOIN arbr_users u ON u.id = r.user_id
             WHERE r.status = "pending"
             ORDER BY r.created_at ASC, r.id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    $agents = $db->query(
        'SELECT
            id, agent_key, name, role, description, status,
            icon, color, is_builtin, position_x, position_y,
            metadata, created_at, updated_at
         FROM arbr_agents
         ORDER BY id'
    )->fetchAll(PDO::FETCH_ASSOC);

    $agents = apiDecodeRows($agents, ['metadata']);

    $links = $db->query(
        'SELECT
            id, source_agent_id, target_agent_id,
            link_type, metadata, created_at
         FROM arbr_agent_links
         ORDER BY id'
    )->fetchAll(PDO::FETCH_ASSOC);

    $links = apiDecodeRows($links, ['metadata']);

    /*
     * Директор видит полные описания задач.
     * Сотрудник видит описание новых задач и задач,
     * назначенных непосредственно ему.
     * Чужие result_summary не передаются.
     */
    $taskSql = '
        SELECT
            t.id,
            t.task_key,
            t.title,
            CASE
                WHEN :is_director = 1
                  OR t.status = "new"
                  OR aa.assigned_user_id = :current_user
                THEN t.description
                ELSE ""
            END AS description,
            t.status,
            t.priority,
            t.assigned_agent_id,
            t.created_by,
            t.due_at,
            CASE
                WHEN :is_director_summary = 1
                  OR aa.assigned_user_id = :current_user_summary
                THEN t.result_summary
                ELSE ""
            END AS result_summary,
            t.payload,
            t.created_at,
            t.updated_at,
            aa.assigned_user_id,
            aa.assigned_at,
            aa.updated_at AS assignment_updated_at,
            u.username AS assigned_username,
            u.display_name AS assigned_display_name
        FROM arbr_tasks t
        LEFT JOIN arbr_task_assignments aa
            ON aa.task_id = t.id
        LEFT JOIN arbr_users u
            ON u.id = aa.assigned_user_id
        ORDER BY t.created_at DESC, t.id DESC
    ';

    $stmt = $db->prepare($taskSql);
    $stmt->execute([
        ':is_director' => $isManager ? 1 : 0,
        ':current_user' => $user['id'],
        ':is_director_summary' => $isManager ? 1 : 0,
        ':current_user_summary' => $user['id'],
    ]);

    $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $tasks = apiDecodeRows($tasks, ['payload']);

    foreach ($tasks as &$task) {
        $task['id'] = (int)$task['id'];

        $task['assigned_agent_id'] =
            $task['assigned_agent_id'] !== null
                ? (int)$task['assigned_agent_id']
                : null;

        $task['assigned_user_id'] =
            $task['assigned_user_id'] !== null
                ? (int)$task['assigned_user_id']
                : null;
    }
    unset($task);

    /*
     * Директор видит все результаты, включая ожидающие проверки.
     * Сотрудники видят общие результаты только завершённых задач,
     * по которым результат принят. Личные черновики и результаты,
     * ожидающие проверки или возвращённые на доработку, не раскрываются.
     */
    if ($isManager) {
        $stmt = $db->query(
            'SELECT
                r.id, r.task_id, r.agent_id, r.submitted_by,
                r.content, r.status, r.payload, r.created_at, r.updated_at,
                u.username AS submitted_username,
                u.display_name AS submitted_display_name
             FROM arbr_task_results r
             LEFT JOIN arbr_users u ON u.id = r.submitted_by
             ORDER BY r.created_at DESC, r.id DESC'
        );
    } else {
        $stmt = $db->prepare(
            'SELECT
                r.id, r.task_id, r.agent_id, r.submitted_by,
                r.content, r.status, r.payload, r.created_at, r.updated_at,
                u.username AS submitted_username,
                u.display_name AS submitted_display_name
             FROM arbr_task_results r
             INNER JOIN arbr_tasks t ON t.id = r.task_id
             LEFT JOIN arbr_users u ON u.id = r.submitted_by
             WHERE r.status = "approved"
               AND t.status = "done"
             ORDER BY r.created_at DESC, r.id DESC'
        );

        $stmt->execute();
    }

    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $results = apiDecodeRows($results, ['payload']);

    foreach ($results as &$result) {
        $result['id'] = (int)$result['id'];
        $result['task_id'] = (int)$result['task_id'];

        $result['agent_id'] = $result['agent_id'] !== null
            ? (int)$result['agent_id']
            : null;

        $result['submitted_by'] = $result['submitted_by'] !== null
            ? (int)$result['submitted_by']
            : null;
    }
    unset($result);

    /*
     * Все активные участники получают персональные узлы.
     * Статистика загружается отдельно для каждого участника.
     */
    $people = $db->query(
        'SELECT
            u.id,
            u.username,
            u.display_name,
            u.role,
            u.status,
            u.created_at,
            u.last_login_at,
            pa.admin_role AS panel_admin_role,
            COALESCE(n.position_x, 0) AS position_x,
            COALESCE(n.position_y, 0) AS position_y
         FROM arbr_users u
         LEFT JOIN arbr_admins pa
            ON pa.user_id = u.id
         LEFT JOIN arbr_user_map_nodes n
            ON n.user_id = u.id
         WHERE u.status = "active"
           AND (
                LOWER(u.role) IN ("director", "employee", "tester", "marketer", "it", "accountant")
                OR LOWER(COALESCE(pa.admin_role, "")) = "admin"
           )
         ORDER BY
            CASE
                WHEN LOWER(u.role) = "director" THEN 0
                WHEN LOWER(COALESCE(pa.admin_role, "")) = "admin" THEN 1
                ELSE 2
            END,
            u.id'
    )->fetchAll(PDO::FETCH_ASSOC);

    $preferenceRows = [];
    $preferenceQuery = $db->query(
        'SELECT user_id, profile_emoji, profile_bio, wallet_address
         FROM arbr_user_preferences'
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($preferenceQuery as $preferenceRow) {
        $preferenceRows[(int)$preferenceRow['user_id']] = $preferenceRow;
    }

    $directorBalances = [];
    if ($isDirector) {
        $balanceRows = $db->query(
            'SELECT b.user_id, b.amount, b.currency, b.updated_at
             FROM arbr_balances b
             INNER JOIN (
                SELECT user_id, MAX(id) AS latest_id
                FROM arbr_balances
                GROUP BY user_id
             ) latest ON latest.latest_id = b.id'
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($balanceRows as $balanceRow) {
            $directorBalances[(int)$balanceRow['user_id']] = [
                'amount' => $balanceRow['amount'] !== null && $balanceRow['amount'] !== ''
                    ? $balanceRow['amount'] : '0',
                'currency' => !empty($balanceRow['currency']) ? $balanceRow['currency'] : 'ARBR',
                'updated_at' => $balanceRow['updated_at'] ?? null,
            ];
        }
    }

    foreach ($people as &$person) {
        $personPreferences = $preferenceRows[(int)$person['id']] ?? [];
        $person['profile_emoji'] = $personPreferences['profile_emoji'] ?? '🌳';
        $person['profile_bio'] = $personPreferences['profile_bio'] ?? '';
        $person['id'] = (int)$person['id'];
        $person['position_x'] = (float)$person['position_x'];
        $person['position_y'] = (float)$person['position_y'];

        $person['is_current_user'] =
            ((int)$person['id'] === $user['id']);

        if ($isDirector) {
            $person['wallet_address'] = $personPreferences['wallet_address'] ?? '';
            $person['balance'] = $directorBalances[(int)$person['id']] ?? [
                'amount' => '0',
                'currency' => 'ARBR',
                'updated_at' => null,
            ];
        }

        $stats = apiGetPersonStats($db, (int)$person['id']);

        $person['active_tasks_count'] =
            $stats['active_tasks_count'];

        $person['completed_tasks_count'] =
            $stats['completed_tasks_count'];

        $person['current_task'] =
            $stats['current_task'];
    }
    unset($person);

    $userAgentLinks = $db->query(
        'SELECT
            l.id,
            l.user_id,
            l.agent_id,
            l.created_by,
            l.created_at,
            a.agent_key,
            a.name AS agent_name
         FROM arbr_user_agent_links l
         INNER JOIN arbr_agents a
            ON a.id = l.agent_id
         INNER JOIN arbr_users u
            ON u.id = l.user_id
         WHERE u.status = "active"
         ORDER BY l.id'
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($userAgentLinks as &$link) {
        $link['id'] = (int)$link['id'];
        $link['user_id'] = (int)$link['user_id'];
        $link['agent_id'] = (int)$link['agent_id'];
        $link['created_by'] = (int)$link['created_by'];
    }
    unset($link);

    /*
     * Каждый пользователь получает собственный баланс в user.
     * Директор дополнительно получает кошельки и балансы сотрудников
     * в people; обычным сотрудникам эти данные не передаются.
     */
    $balanceStmt = $db->prepare(
        'SELECT amount, currency, updated_at
         FROM arbr_balances
         WHERE user_id = :user_id
         ORDER BY id DESC
         LIMIT 1'
    );
    $balanceStmt->execute([':user_id' => $user['id']]);
    $balanceRow = $balanceStmt->fetch(PDO::FETCH_ASSOC);
    $ownBalance = [
        'amount' => ($balanceRow && $balanceRow['amount'] !== null && $balanceRow['amount'] !== '')
            ? $balanceRow['amount']
            : '0',
        'currency' => ($balanceRow && !empty($balanceRow['currency']))
            ? $balanceRow['currency']
            : 'ARBR',
        'updated_at' => $balanceRow['updated_at'] ?? null,
    ];

    apiResponse([
        'ok' => true,
        'csrf' => $_SESSION['csrf_token'] ?? '',

        'user' => [
            'id' => $user['id'],
            'username' => $user['username'],
            'email' => $user['email'],
            'display_name' => $user['display_name'],
            'role' => $user['role'],
            'status' => $user['status'],
            'created_at' => $user['created_at'],
            'last_login_at' => $user['last_login_at'],
            'admin_role' => $user['admin_role'],
            'is_director' => $isDirector,
            'is_admin' => apiIsAdmin($user),
            'profile_emoji' => $preferenceRows[$user['id']]['profile_emoji'] ?? '🌳',
            'profile_bio' => $preferenceRows[$user['id']]['profile_bio'] ?? '',
            'wallet_address' => $preferenceRows[$user['id']]['wallet_address'] ?? '',
            'balance' => $ownBalance,
        ],

        'agents' => $agents,
        'links' => $links,
        'tasks' => $tasks,
        'results' => $results,
        'people' => $people,
        'user_agent_links' => $userAgentLinks,
        'password_reset_requests' => $isDirector ? $passwordResetRequests : [],
    ]);
}

try {
    $db = arbr_db();

    $method = strtoupper(
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );

    $action = apiText($_GET['action'] ?? '', 80);

    /*
     * Публичная заявка на сброс пароля.
     * Ответ одинаковый для существующего и неизвестного логина,
     * чтобы не раскрывать наличие учётных записей.
     */
    if ($method === 'POST' && $action === 'request_password_reset') {
        $input = apiInput();
        $username = apiText($input['username'] ?? '', 64);
        $note = apiText($input['note'] ?? '', 500);

        if (!preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)) {
            apiResponse([
                'ok' => false,
                'error' => 'Проверьте логин. Допустимы 3–64 латинских символа, цифры, точка, дефис и подчёркивание.',
            ], 400);
        }

        $lastRequestAt = (int)($_SESSION['arbr_password_reset_last_request'] ?? 0);
        if ($lastRequestAt > 0 && time() - $lastRequestAt < 30) {
            apiResponse([
                'ok' => false,
                'error' => 'Подождите 30 секунд перед повторной отправкой.',
            ], 429);
        }
        $_SESSION['arbr_password_reset_last_request'] = time();

        apiEnsurePasswordResetRequestsTable($db);

        $userStmt = $db->prepare(
            'SELECT id, username, role, status
             FROM arbr_users
             WHERE username = :username
             LIMIT 1'
        );
        $userStmt->execute([':username' => $username]);
        $requestedUser = $userStmt->fetch(PDO::FETCH_ASSOC);

        if (
            $requestedUser
            && $requestedUser['status'] === 'active'
            && in_array(
                strtolower((string)$requestedUser['role']),
                ['employee', 'tester', 'marketer', 'it', 'accountant'],
                true
            )
        ) {
            $pendingStmt = $db->prepare(
                'SELECT id
                 FROM arbr_password_reset_requests
                 WHERE user_id = :user_id AND status = "pending"
                 LIMIT 1'
            );
            $pendingStmt->execute([':user_id' => (int)$requestedUser['id']]);

            if (!$pendingStmt->fetchColumn()) {
                $insert = $db->prepare(
                    'INSERT INTO arbr_password_reset_requests
                        (user_id, username_requested, request_note, status)
                     VALUES
                        (:user_id, :username, :note, "pending")'
                );
                $insert->execute([
                    ':user_id' => (int)$requestedUser['id'],
                    ':username' => $requestedUser['username'],
                    ':note' => $note !== '' ? $note : null,
                ]);
            }
        }

        apiResponse([
            'ok' => true,
            'message' => 'Если активная учётная запись с таким логином существует, заявка будет передана директору ARBR. Дождитесь связи с вами.',
        ]);
    }

    $user = apiUser($db);

    if (arbrManagementReportsHandle($db, $user, $method, $action, null)) {
        exit;
    }

    if ($method === 'GET' && $action === 'tutorial_reward_status') {
        apiEnsureBalanceTransactionsTable($db);
        $role = strtolower((string)($user['role'] ?? ''));
        if (!apiIsDirector($user) && !in_array($role, ['employee', 'tester', 'marketer', 'it', 'accountant'], true)) {
            apiResponse(['ok' => false, 'error' => 'Награда доступна участникам команды ARBR.'], 403);
        }
        $referenceKey = 'tutorial_reward_150_v1_user_' . (int)$user['id'];
        $rewardStmt = $db->prepare(
            'SELECT id FROM arbr_balance_transactions
             WHERE reference_key = :reference_key AND user_id = :user_id
             LIMIT 1'
        );
        $rewardStmt->execute([
            ':reference_key' => $referenceKey,
            ':user_id' => (int)$user['id'],
        ]);
        apiResponse([
            'ok' => true,
            'received' => (bool)$rewardStmt->fetch(PDO::FETCH_ASSOC),
            'amount' => 150,
            'currency' => 'ARBR',
        ]);
    }

    if ($method === 'GET' && $action === 'bootstrap') {
        apiBootstrap($db, $user);
    }

    if ($method === 'GET') {
        apiResponse([
            'ok' => false,
            'error' => 'Неизвестное GET-действие.',
        ], 404);
    }

    if ($method !== 'POST') {
        apiResponse([
            'ok' => false,
            'error' => 'Метод не поддерживается.',
        ], 405);
    }

    $input = apiInput();
    apiRequireCsrf($input);

    $action = apiText(
        $input['action'] ?? $_GET['action'] ?? '',
        80
    );

    if (arbrManagementReportsHandle($db, $user, $method, $action, $input)) {
        exit;
    }

    if (arbrWorkspaceHandle($db, $user, $method, $action, $input)) {
        exit;
    }

    switch ($action) {
        case 'claim_tutorial_reward': {
            apiEnsureBalanceTransactionsTable($db);
            $role = strtolower((string)($user['role'] ?? ''));
            if (!apiIsDirector($user) && !in_array($role, ['employee', 'tester', 'marketer', 'it', 'accountant'], true)) {
                apiResponse(['ok' => false, 'error' => 'Награда доступна участникам команды ARBR.'], 403);
            }

            $userId = (int)$user['id'];
            $referenceKey = 'tutorial_reward_150_v1_user_' . $userId;
            $db->beginTransaction();
            try {
                // Блокировка строки пользователя исключает двойное начисление
                // при двух одновременных нажатиях с разных вкладок.
                $userLock = $db->prepare(
                    'SELECT id, status FROM arbr_users WHERE id = :id LIMIT 1 FOR UPDATE'
                );
                $userLock->execute([':id' => $userId]);
                $lockedUser = $userLock->fetch(PDO::FETCH_ASSOC);
                if (!$lockedUser || $lockedUser['status'] !== 'active') {
                    $db->rollBack();
                    apiResponse(['ok' => false, 'error' => 'Аккаунт неактивен. Войдите снова.'], 403);
                }

                $existingStmt = $db->prepare(
                    'SELECT id FROM arbr_balance_transactions
                     WHERE reference_key = :reference_key AND user_id = :user_id
                     LIMIT 1'
                );
                $existingStmt->execute([
                    ':reference_key' => $referenceKey,
                    ':user_id' => $userId,
                ]);
                $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

                if ($existing) {
                    $balanceStmt = $db->prepare(
                        'SELECT amount FROM arbr_balances
                         WHERE user_id = :user_id ORDER BY id DESC LIMIT 1'
                    );
                    $balanceStmt->execute([':user_id' => $userId]);
                    $balance = $balanceStmt->fetchColumn();
                    $db->commit();
                    apiResponse([
                        'ok' => true,
                        'received' => true,
                        'amount' => 150,
                        'currency' => 'ARBR',
                        'balance' => $balance !== false ? $balance : '0',
                        'message' => 'Награда за обучение уже находится на вашем балансе.',
                    ]);
                }

                $balanceStmt = $db->prepare(
                    'SELECT id, amount FROM arbr_balances
                     WHERE user_id = :user_id ORDER BY id DESC LIMIT 1 FOR UPDATE'
                );
                $balanceStmt->execute([':user_id' => $userId]);
                $balanceRow = $balanceStmt->fetch(PDO::FETCH_ASSOC);
                $before = $balanceRow && $balanceRow['amount'] !== null
                    ? (float)$balanceRow['amount'] : 0.0;
                $after = $before + 150;
                $afterSql = number_format($after, 6, '.', '');

                if ($balanceRow) {
                    $balanceId = (int)$balanceRow['id'];
                    $saveBalance = $db->prepare(
                        'UPDATE arbr_balances
                         SET amount = :amount, currency = "ARBR", updated_at = CURRENT_TIMESTAMP
                         WHERE id = :id'
                    );
                    $saveBalance->execute([':amount' => $afterSql, ':id' => $balanceId]);
                } else {
                    $saveBalance = $db->prepare(
                        'INSERT INTO arbr_balances (user_id, amount, currency, updated_at)
                         VALUES (:user_id, :amount, "ARBR", CURRENT_TIMESTAMP)'
                    );
                    $saveBalance->execute([':user_id' => $userId, ':amount' => $afterSql]);
                    $balanceId = (int)$db->lastInsertId();
                }

                $log = $db->prepare(
                    'INSERT INTO arbr_balance_transactions
                        (balance_id, user_id, amount, transaction_type, description, reference_key, created_by)
                     VALUES
                        (:balance_id, :user_id, "150.0000", "credit", :description, :reference_key, :created_by)'
                );
                $log->execute([
                    ':balance_id' => $balanceId,
                    ':user_id' => $userId,
                    ':description' => 'Награда ARBR за первое прохождение обучения Agent Hub',
                    ':reference_key' => $referenceKey,
                    ':created_by' => $userId,
                ]);

                $db->commit();
                apiResponse([
                    'ok' => true,
                    'received' => false,
                    'amount_added' => '150.0000',
                    'amount' => 150,
                    'balance' => $afterSql,
                    'currency' => 'ARBR',
                    'message' => 'Награда за первое прохождение обучения начислена.',
                ]);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }

        case 'credit_employee_balance': {
            apiRequireDirector($user);
            apiEnsureBalanceTransactionsTable($db);

            $targetUserId = apiId($input['user_id'] ?? null);
            $amountRaw = trim((string)($input['amount'] ?? ''));
            $operationKey = apiText($input['operation_key'] ?? '', 64);
            $note = apiText($input['note'] ?? '', 500);

            if (!$targetUserId) {
                apiResponse(['ok' => false, 'error' => 'Выберите сотрудника.'], 400);
            }
            if (!preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,4})?$/', $amountRaw)) {
                apiResponse(['ok' => false, 'error' => 'Укажите сумму больше нуля, не более 1 000 000 000 ARBR и максимум 4 знака после запятой.'], 400);
            }
            $amount = (float)$amountRaw;
            if (!is_finite($amount) || $amount <= 0 || $amount > 1000000000) {
                apiResponse(['ok' => false, 'error' => 'Сумма начисления должна быть больше нуля и не превышать 1 000 000 000 ARBR.'], 400);
            }
            if (!preg_match('/^[a-fA-F0-9-]{16,64}$/', $operationKey)) {
                apiResponse(['ok' => false, 'error' => 'Не удалось подтвердить операцию. Обновите страницу и повторите попытку.'], 400);
            }

            $db->beginTransaction();
            try {
                $targetStmt = $db->prepare(
                    'SELECT id, role, status
                     FROM arbr_users
                     WHERE id = :id
                     LIMIT 1
                     FOR UPDATE'
                );
                $targetStmt->execute([':id' => $targetUserId]);
                $target = $targetStmt->fetch(PDO::FETCH_ASSOC);

                if (
                    !$target
                    || $target['status'] !== 'active'
                    || !(
                        in_array(strtolower((string)$target['role']), ['employee', 'tester', 'marketer', 'it', 'accountant'], true)
                        || ((int)$target['id'] === (int)$user['id'] && strtolower((string)$target['role']) === 'director')
                    )
                ) {
                    $db->rollBack();
                    apiResponse(['ok' => false, 'error' => 'Активный аккаунт сотрудника не найден.'], 404);
                }

                $existingOperation = $db->prepare(
                    'SELECT id, user_id
                     FROM arbr_balance_transactions
                     WHERE reference_key = :reference_key
                     LIMIT 1'
                );
                $existingOperation->execute([':reference_key' => $operationKey]);
                $existing = $existingOperation->fetch(PDO::FETCH_ASSOC);

                if ($existing) {
                    if ((int)$existing['user_id'] !== $targetUserId) {
                        $db->rollBack();
                        apiResponse(['ok' => false, 'error' => 'Ключ операции уже использован для другого сотрудника.'], 409);
                    }

                    $currentBalanceStmt = $db->prepare(
                        'SELECT amount
                         FROM arbr_balances
                         WHERE user_id = :user_id
                         ORDER BY id DESC
                         LIMIT 1'
                    );
                    $currentBalanceStmt->execute([':user_id' => $targetUserId]);
                    $currentBalance = $currentBalanceStmt->fetchColumn();

                    $db->commit();
                    apiResponse([
                        'ok' => true,
                        'duplicate' => true,
                        'user_id' => $targetUserId,
                        'balance' => $currentBalance !== false ? $currentBalance : '0',
                        'message' => 'Это начисление уже было сохранено. Повторно токены не начислялись.',
                    ]);
                }

                $balanceStmt = $db->prepare(
                    'SELECT id, amount, currency
                     FROM arbr_balances
                     WHERE user_id = :user_id
                     ORDER BY id DESC
                     LIMIT 1
                     FOR UPDATE'
                );
                $balanceStmt->execute([':user_id' => $targetUserId]);
                $balanceRow = $balanceStmt->fetch(PDO::FETCH_ASSOC);

                $before = $balanceRow && $balanceRow['amount'] !== null
                    ? (float)$balanceRow['amount'] : 0.0;
                $after = $before + $amount;
                if (!is_finite($after) || $after > 999999999999999999) {
                    throw new RuntimeException('Баланс сотрудника превышает допустимый предел.');
                }

                $beforeSql = number_format($before, 6, '.', '');
                $amountSql = number_format($amount, 6, '.', '');
                $afterSql = number_format($after, 6, '.', '');

                if ($balanceRow) {
                    $balanceId = (int)$balanceRow['id'];
                    $saveBalance = $db->prepare(
                        'UPDATE arbr_balances
                         SET amount = :amount, currency = "ARBR", updated_at = CURRENT_TIMESTAMP
                         WHERE id = :id'
                    );
                    $saveBalance->execute([
                        ':amount' => $afterSql,
                        ':id' => $balanceId,
                    ]);
                } else {
                    $saveBalance = $db->prepare(
                        'INSERT INTO arbr_balances (user_id, amount, currency, updated_at)
                         VALUES (:user_id, :amount, "ARBR", CURRENT_TIMESTAMP)'
                    );
                    $saveBalance->execute([
                        ':user_id' => $targetUserId,
                        ':amount' => $afterSql,
                    ]);
                    $balanceId = (int)$db->lastInsertId();
                }

                $log = $db->prepare(
                    'INSERT INTO arbr_balance_transactions
                        (balance_id, user_id, amount, transaction_type, description, reference_key, created_by)
                     VALUES
                        (:balance_id, :user_id, :amount, "credit", :description, :reference_key, :created_by)'
                );
                $log->execute([
                    ':balance_id' => $balanceId,
                    ':user_id' => $targetUserId,
                    ':amount' => $amountSql,
                    ':description' => $note !== '' ? $note : 'Начисление ARBR директором',
                    ':reference_key' => $operationKey,
                    ':created_by' => (int)$user['id'],
                ]);

                $db->commit();

                apiResponse([
                    'ok' => true,
                    'duplicate' => false,
                    'user_id' => $targetUserId,
                    'amount_added' => $amountSql,
                    'balance' => $afterSql,
                    'currency' => 'ARBR',
                    'message' => 'Токены ARBR начислены сотруднику.',
                ]);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                if ($e instanceof PDOException && $e->getCode() === '23000') {
                    apiResponse(['ok' => false, 'error' => 'Операция с таким ключом уже зарегистрирована. Обновите список балансов.'], 409);
                }

                /*
                 * Временная безопасная диагностика начислений.
                 * Возвращаем только класс ошибки и SQLSTATE,
                 * без текста SQL-запросов, данных БД и конфигурации.
                 */
                if (apiIsDirector($user)) {
                    $diagnosticCode = (string)$e->getCode();
                    if ($e instanceof PDOException && isset($e->errorInfo[0])) {
                        $diagnosticCode = (string)$e->errorInfo[0];
                    }

                    apiResponse([
                        'ok' => false,
                        'error' => 'Ошибка начисления. Код диагностики: '
                            . get_class($e) . ' / ' . $diagnosticCode,
                    ], 500);
                }

                throw $e;
            }
        }

        case 'resolve_password_reset': {
            apiRequireDirector($user);

            $requestId = apiId($input['request_id'] ?? null);
            $newPassword = is_string($input['new_password'] ?? null)
                ? (string)$input['new_password']
                : '';

            if (!$requestId) {
                apiResponse(['ok' => false, 'error' => 'Заявка не найдена.'], 400);
            }
            if (strlen($newPassword) < 12 || strlen($newPassword) > 1024) {
                apiResponse(['ok' => false, 'error' => 'Новый пароль должен содержать от 12 до 1024 символов.'], 400);
            }

            apiEnsurePasswordResetRequestsTable($db);
            $db->beginTransaction();

            try {
                $requestStmt = $db->prepare(
                    'SELECT id, user_id, status
                     FROM arbr_password_reset_requests
                     WHERE id = :id
                     LIMIT 1
                     FOR UPDATE'
                );
                $requestStmt->execute([':id' => $requestId]);
                $request = $requestStmt->fetch(PDO::FETCH_ASSOC);

                if (!$request || $request['status'] !== 'pending' || empty($request['user_id'])) {
                    $db->rollBack();
                    apiResponse(['ok' => false, 'error' => 'Заявка уже обработана или недействительна.'], 409);
                }

                $targetStmt = $db->prepare(
                    'SELECT id, role, status
                     FROM arbr_users
                     WHERE id = :id
                     LIMIT 1
                     FOR UPDATE'
                );
                $targetStmt->execute([':id' => (int)$request['user_id']]);
                $target = $targetStmt->fetch(PDO::FETCH_ASSOC);

                if (
                    !$target
                    || $target['status'] !== 'active'
                    || !in_array(
                        strtolower((string)$target['role']),
                        ['employee', 'tester', 'marketer', 'it', 'accountant'],
                        true
                    )
                ) {
                    $db->rollBack();
                    apiResponse(['ok' => false, 'error' => 'Учётная запись сотрудника недоступна для сброса пароля.'], 409);
                }

                $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
                if ($passwordHash === false) {
                    throw new RuntimeException('Не удалось создать хеш пароля.');
                }

                $updateUser = $db->prepare(
                    'UPDATE arbr_users
                     SET password_hash = :password_hash
                     WHERE id = :id'
                );
                $updateUser->execute([
                    ':password_hash' => $passwordHash,
                    ':id' => (int)$target['id'],
                ]);

                $resolveStmt = $db->prepare(
                    'UPDATE arbr_password_reset_requests
                     SET status = "resolved",
                         resolved_by = :director_id,
                         resolved_at = CURRENT_TIMESTAMP
                     WHERE id = :id AND status = "pending"'
                );
                $resolveStmt->execute([
                    ':director_id' => $user['id'],
                    ':id' => $requestId,
                ]);

                if ($resolveStmt->rowCount() !== 1) {
                    throw new RuntimeException('Не удалось закрыть заявку.');
                }

                $db->commit();

                apiResponse([
                    'ok' => true,
                    'message' => 'Пароль сотрудника изменён. Передайте его сотруднику безопасным способом.',
                    'request_id' => $requestId,
                    'user_id' => (int)$target['id'],
                ]);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }

        case 'save_profile': {
            apiEnsureUserPreferencesTable($db);

            $targetUserId = apiId($input['user_id'] ?? null) ?? $user['id'];
            $isOwnProfile = $targetUserId === $user['id'];

            if (!$isOwnProfile && !apiIsDirector($user)) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Редактировать профили других участников может только директор ARBR.',
                ], 403);
            }

            $displayName = apiText($input['display_name'] ?? '', 120);
            $bio = apiText($input['bio'] ?? '', 2000);
            $hasRole = array_key_exists('role', $input);

            if ($displayName === '') {
                apiResponse([
                    'ok' => false,
                    'error' => 'Укажите имя для профиля.',
                ], 400);
            }

            $targetStmt = $db->prepare(
                'SELECT id
                 FROM arbr_users
                 WHERE id = :id
                   AND status = "active"
                   AND LOWER(role) IN ("director", "employee", "tester", "marketer", "it", "accountant")
                 LIMIT 1'
            );
            $targetStmt->execute([':id' => $targetUserId]);

            if (!$targetStmt->fetchColumn()) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Участник не найден.',
                ], 404);
            }

            if ($hasRole) {
                if (!apiIsDirector($user)) {
                    apiResponse([
                        'ok' => false,
                        'error' => 'Изменять роли участников может только директор ARBR.',
                    ], 403);
                }

                $newRole = strtolower(apiText($input['role'] ?? '', 32));
                if (!in_array($newRole, ['director', 'employee', 'tester', 'marketer', 'it', 'accountant'], true)) {
                    apiResponse([
                        'ok' => false,
                        'error' => 'Недопустимая роль участника.',
                    ], 400);
                }

                $roleStmt = $db->prepare(
                    'UPDATE arbr_users SET role = :role WHERE id = :id'
                );
                $roleStmt->execute([
                    ':role' => $newRole,
                    ':id' => $targetUserId,
                ]);
            }

            $nameStmt = $db->prepare(
                'UPDATE arbr_users
                 SET display_name = :display_name
                 WHERE id = :id'
            );
            $nameStmt->execute([
                ':display_name' => $displayName,
                ':id' => $targetUserId,
            ]);

            $bioStmt = $db->prepare(
                'INSERT INTO arbr_user_preferences
                    (user_id, profile_emoji, profile_bio)
                 VALUES
                    (:user_id, "🌳", :bio)
                 ON DUPLICATE KEY UPDATE
                    profile_bio = VALUES(profile_bio)'
            );
            $bioStmt->execute([
                ':user_id' => $targetUserId,
                ':bio' => $bio,
            ]);

            $roleResultStmt = $db->prepare(
                'SELECT role FROM arbr_users WHERE id = :id LIMIT 1'
            );
            $roleResultStmt->execute([':id' => $targetUserId]);
            $savedRole = (string)$roleResultStmt->fetchColumn();

            apiResponse([
                'ok' => true,
                'user_id' => $targetUserId,
                'display_name' => $displayName,
                'profile_bio' => $bio,
                'role' => $savedRole,
            ]);
        }

        case 'save_wallet_address': {
            apiEnsureUserPreferencesTable($db);

            $walletAddress = trim(apiText($input['wallet_address'] ?? '', 42));
            if ($walletAddress !== '' && !preg_match('/^0x[a-fA-F0-9]{40}$/', $walletAddress)) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Некорректный адрес Ethereum. Адрес Rabby должен начинаться с 0x и содержать 40 шестнадцатеричных символов после префикса.',
                ], 400);
            }

            $stmt = $db->prepare(
                'INSERT INTO arbr_user_preferences
                    (user_id, profile_emoji, wallet_address)
                 VALUES
                    (:user_id, "🌳", :wallet_address)
                 ON DUPLICATE KEY UPDATE
                    wallet_address = VALUES(wallet_address)'
            );
            $stmt->execute([
                ':user_id' => $user['id'],
                ':wallet_address' => $walletAddress !== '' ? $walletAddress : null,
            ]);

            apiResponse([
                'ok' => true,
                'wallet_address' => $walletAddress,
                'message' => $walletAddress !== ''
                    ? 'Адрес Rabby Wallet сохранён.'
                    : 'Адрес кошелька удалён.',
            ]);
        }

        case 'save_profile_emoji': {
            apiEnsureUserPreferencesTable($db);
            $emoji = apiText($input['emoji'] ?? '', 16);
            $allowedEmojis = ['🌳','🌱','🌿','🍀','🌲','🌴','🌵','🌻','🌼','🌸','🍃','🌍','⭐','✨','🦋','🐝','🦉','🦊','🐢','💚','💎','🔥','🚀','🪴'];
            if (!in_array($emoji, $allowedEmojis, true)) {
                apiResponse(['ok' => false, 'error' => 'Выберите эмодзи из предложенного списка.'], 400);
            }
            $stmt = $db->prepare(
                'INSERT INTO arbr_user_preferences (user_id, profile_emoji)
                 VALUES (:user_id, :emoji)
                 ON DUPLICATE KEY UPDATE profile_emoji = VALUES(profile_emoji)'
            );
            $stmt->execute([':user_id' => $user['id'], ':emoji' => $emoji]);
            apiResponse(['ok' => true, 'user_id' => $user['id'], 'profile_emoji' => $emoji]);
        }

        case 'save_user_node_position': {
            $targetUserId = apiId($input['user_id'] ?? null);

            if (!$targetUserId) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Не указан пользователь.',
                ], 400);
            }

            if (
                $targetUserId !== $user['id']
                && !apiIsDirector($user)
            ) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Вы можете перемещать только собственный узел.',
                ], 403);
            }

            if (
                !isset($input['position_x'], $input['position_y'])
                || !is_numeric($input['position_x'])
                || !is_numeric($input['position_y'])
            ) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Некорректные координаты.',
                ], 400);
            }

            $x = (float)$input['position_x'];
            $y = (float)$input['position_y'];

            if (
                !is_finite($x)
                || !is_finite($y)
                || abs($x) > 100000
                || abs($y) > 100000
            ) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Координаты выходят за пределы.',
                ], 400);
            }

            $stmt = $db->prepare(
                'SELECT id
                 FROM arbr_users
                 WHERE id = :id
                   AND status = "active"
                   AND (
                        LOWER(role) IN ("director", "employee", "tester", "marketer", "it", "accountant")
                        OR EXISTS (
                            SELECT 1
                            FROM arbr_admins panel_admin
                            WHERE panel_admin.user_id = arbr_users.id
                              AND LOWER(panel_admin.admin_role) = "admin"
                        )
                   )
                 LIMIT 1'
            );

            $stmt->execute([':id' => $targetUserId]);

            if (!$stmt->fetchColumn()) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Пользователь не найден.',
                ], 404);
            }

            $stmt = $db->prepare(
                'INSERT INTO arbr_user_map_nodes
                    (user_id, position_x, position_y)
                 VALUES
                    (:user_id, :x, :y)
                 ON DUPLICATE KEY UPDATE
                    position_x = VALUES(position_x),
                    position_y = VALUES(position_y)'
            );

            $stmt->execute([
                ':user_id' => $targetUserId,
                ':x' => $x,
                ':y' => $y,
            ]);

            apiResponse([
                'ok' => true,
                'user_id' => $targetUserId,
                'position_x' => $x,
                'position_y' => $y,
            ]);
        }

        case 'save_user_agent_link': {
            $agentId = apiId($input['agent_id'] ?? null);

            if (!$agentId) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Не указан агент.',
                ], 400);
            }

            $agent = apiValidateUserAgentConnection(
                $db,
                $user,
                $agentId
            );

            $stmt = $db->prepare(
                'SELECT id
                 FROM arbr_user_agent_links
                 WHERE user_id = :user_id
                   AND agent_id = :agent_id
                 LIMIT 1'
            );

            $stmt->execute([
                ':user_id' => $user['id'],
                ':agent_id' => $agentId,
            ]);

            $existingId = $stmt->fetchColumn();

            if ($existingId) {
                apiResponse([
                    'ok' => true,
                    'id' => (int)$existingId,
                    'already_exists' => true,
                ]);
            }

            $stmt = $db->prepare(
                'INSERT INTO arbr_user_agent_links
                    (user_id, agent_id, created_by)
                 VALUES
                    (:user_id, :agent_id, :created_by)'
            );

            $stmt->execute([
                ':user_id' => $user['id'],
                ':agent_id' => $agentId,
                ':created_by' => $user['id'],
            ]);

            apiResponse([
                'ok' => true,
                'id' => (int)$db->lastInsertId(),
                'user_id' => $user['id'],
                'agent_id' => $agentId,
                'agent_key' => $agent['agent_key'],
            ]);
        }

        case 'delete_user_agent_link': {
            $linkId = apiId($input['id'] ?? null);

            if (!$linkId) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Не указана связь.',
                ], 400);
            }

            $stmt = $db->prepare(
                'SELECT id, user_id
                 FROM arbr_user_agent_links
                 WHERE id = :id
                 LIMIT 1'
            );

            $stmt->execute([':id' => $linkId]);
            $link = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$link) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Связь не найдена.',
                ], 404);
            }

            if (
                (int)$link['user_id'] !== $user['id']
                && !apiIsDirector($user)
            ) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Недостаточно прав.',
                ], 403);
            }

            $stmt = $db->prepare(
                'DELETE FROM arbr_user_agent_links WHERE id = :id'
            );

            $stmt->execute([':id' => $linkId]);

            apiResponse(['ok' => true]);
        }

        case 'claim_task': {
            $taskId = apiId($input['task_id'] ?? null);

            if (!$taskId) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Некорректный ID задачи.',
                ], 400);
            }

            $db->beginTransaction();

            try {
                $task = apiGetTask($db, $taskId, true);

                if (!$task) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Задача не найдена.',
                    ], 404);
                }

                if ($task['status'] !== 'new') {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Взять можно только новую задачу.',
                    ], 409);
                }

                if ($task['assigned_agent_id'] === null) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'У задачи не указан агент.',
                    ], 409);
                }

                $agent = apiGetAgent(
                    $db,
                    (int)$task['assigned_agent_id']
                );

                if (!$agent) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Агент задачи не найден.',
                    ], 409);
                }

                if (!apiCanClaimForAgent($user, $agent)) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Вам нельзя брать задачи этого агента.',
                    ], 403);
                }

                $assignment = apiGetAssignment(
                    $db,
                    $taskId,
                    true
                );

                if ($assignment) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Задача уже назначена.',
                    ], 409);
                }

                $stmt = $db->prepare(
                    'INSERT INTO arbr_task_assignments
                        (task_id, assigned_user_id)
                     VALUES
                        (:task_id, :user_id)'
                );

                $stmt->execute([
                    ':task_id' => $taskId,
                    ':user_id' => $user['id'],
                ]);

                $stmt = $db->prepare(
                    'UPDATE arbr_tasks
                     SET status = "work"
                     WHERE id = :id AND status = "new"'
                );

                $stmt->execute([':id' => $taskId]);

                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Не удалось изменить статус задачи.'
                    );
                }

                apiCreateUserAgentLink(
                    $db,
                    $user['id'],
                    (int)$task['assigned_agent_id']
                );

                apiHistory(
                    $db,
                    $taskId,
                    $user['id'],
                    'claim_task',
                    [
                        'status' => 'new',
                        'assigned_user_id' => null,
                    ],
                    [
                        'status' => 'work',
                        'assigned_user_id' => $user['id'],
                        'agent_key' => $agent['agent_key'],
                    ]
                );

                $db->commit();

                apiResponse([
                    'ok' => true,
                    'message' => 'Задача назначена вам.',
                    'task_id' => $taskId,
                    'status' => 'work',
                    'assigned_user_id' => $user['id'],
                ]);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }
        }

        case 'submit_task_result':
        case 'save_result': {
            $taskId = apiId($input['task_id'] ?? null);
            $content = apiText($input['content'] ?? '', 30000);

            if (!$taskId || $content === '') {
                apiResponse([
                    'ok' => false,
                    'error' => 'Укажите задачу и заполните результат.',
                ], 400);
            }

            $db->beginTransaction();

            try {
                $task = apiGetTask($db, $taskId, true);

                if (!$task) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Задача не найдена.',
                    ], 404);
                }

                if ($task['status'] !== 'work') {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Отправить результат можно только по задаче в работе.',
                    ], 409);
                }

                $assignment = apiGetAssignment(
                    $db,
                    $taskId,
                    true
                );

                if (
                    !$assignment
                    || (int)$assignment['assigned_user_id'] !== $user['id']
                ) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Эта задача не назначена вам.',
                    ], 403);
                }

                $agentId = $task['assigned_agent_id'] !== null
                    ? (int)$task['assigned_agent_id']
                    : null;
                $isDirectorSubmit = apiIsDirector($user);
                $resultStatus = $isDirectorSubmit ? 'approved' : 'submitted';
                $taskStatus = $isDirectorSubmit ? 'done' : 'review';

                $stmt = $db->prepare(
                    'INSERT INTO arbr_task_results
                        (task_id, agent_id, submitted_by, content, status, payload)
                     VALUES
                        (:task_id, :agent_id, :submitted_by, :content, :status, :payload)'
                );

                $stmt->execute([
                    ':task_id' => $taskId,
                    ':agent_id' => $agentId,
                    ':submitted_by' => $user['id'],
                    ':content' => $content,
                    ':status' => $resultStatus,
                    ':payload' => apiJsonValue(
                        $input['payload'] ?? null
                    ),
                ]);

                $resultId = (int)$db->lastInsertId();

                $stmt = $db->prepare(
                    'UPDATE arbr_tasks
                     SET status = :status,
                         result_summary = :summary
                     WHERE id = :id AND status = "work"'
                );

                $stmt->execute([
                    ':status' => $taskStatus,
                    ':summary' => $content,
                    ':id' => $taskId,
                ]);

                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Не удалось сохранить результат задачи.'
                    );
                }

                if ($isDirectorSubmit) {
                    $stmt = $db->prepare(
                        'DELETE FROM arbr_task_assignments
                         WHERE task_id = :task_id'
                    );
                    $stmt->execute([':task_id' => $taskId]);

                    apiReleaseUserAgentLink(
                        $db,
                        (int)$user['id'],
                        $agentId
                    );
                }

                apiHistory(
                    $db,
                    $taskId,
                    $user['id'],
                    $isDirectorSubmit
                        ? 'submit_task_result_director'
                        : 'submit_task_result',
                    ['status' => 'work'],
                    [
                        'status' => $taskStatus,
                        'result_id' => $resultId,
                        'submitted_by' => $user['id'],
                        'auto_approved' => $isDirectorSubmit,
                        'released_user_id' => $isDirectorSubmit
                            ? (int)$user['id']
                            : null,
                        'released_agent_id' => $isDirectorSubmit
                            ? $agentId
                            : null,
                    ]
                );

                $db->commit();

                apiResponse([
                    'ok' => true,
                    'id' => $resultId,
                    'task_id' => $taskId,
                    'status' => $taskStatus,
                    'message' => $isDirectorSubmit
                        ? 'Результат сохранён и одобрен директором. Задача завершена.'
                        : 'Результат отправлен директору на проверку.',
                ]);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }
        }
        case 'approve_task_result': {
            apiRequireDirector($user);

            $taskId = apiId($input['task_id'] ?? null);
            $resultId = apiId($input['result_id'] ?? null);

            if (!$taskId || !$resultId) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Укажите задачу и результат.',
                ], 400);
            }

            $db->beginTransaction();

            try {
                $task = apiGetTask($db, $taskId, true);

                if (!$task) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Задача не найдена.',
                    ], 404);
                }

                if ($task['status'] !== 'review') {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Задача не находится на проверке.',
                    ], 409);
                }

                $assignment = apiGetAssignment(
                    $db,
                    $taskId,
                    true
                );

                if (!$assignment) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'У задачи нет исполнителя.',
                    ], 409);
                }

                $stmt = $db->prepare(
                    'SELECT id, submitted_by, status
                     FROM arbr_task_results
                     WHERE id = :result_id
                       AND task_id = :task_id
                     LIMIT 1
                     FOR UPDATE'
                );

                $stmt->execute([
                    ':result_id' => $resultId,
                    ':task_id' => $taskId,
                ]);

                $result = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$result) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Результат не найден.',
                    ], 404);
                }

                if (
                    (int)$result['submitted_by']
                    !== (int)$assignment['assigned_user_id']
                ) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Результат отправлен не текущим исполнителем.',
                    ], 409);
                }

                if (!in_array(
                    $result['status'],
                    ['submitted', 'review'],
                    true
                )) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Этот результат уже обработан.',
                    ], 409);
                }

                $stmt = $db->prepare(
                    'UPDATE arbr_task_results
                     SET status = "approved"
                     WHERE id = :id'
                );

                $stmt->execute([':id' => $resultId]);

                $stmt = $db->prepare(
                    'UPDATE arbr_tasks
                     SET status = "done"
                     WHERE id = :id AND status = "review"'
                );

                $stmt->execute([':id' => $taskId]);

                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Не удалось завершить задачу.'
                    );
                }

                $assignedUserId = (int)$assignment['assigned_user_id'];

                $agentId = $task['assigned_agent_id'] !== null
                    ? (int)$task['assigned_agent_id']
                    : null;

                $stmt = $db->prepare(
                    'DELETE FROM arbr_task_assignments
                     WHERE task_id = :task_id'
                );

                $stmt->execute([':task_id' => $taskId]);

                apiReleaseUserAgentLink(
                    $db,
                    $assignedUserId,
                    $agentId
                );

                apiHistory(
                    $db,
                    $taskId,
                    $user['id'],
                    'approve_task_result',
                    ['status' => 'review'],
                    [
                        'status' => 'done',
                        'result_id' => $resultId,
                        'released_user_id' => $assignedUserId,
                        'released_agent_id' => $agentId,
                    ]
                );

                $db->commit();

                apiResponse([
                    'ok' => true,
                    'task_id' => $taskId,
                    'result_id' => $resultId,
                    'status' => 'done',
                    'released_user_id' => $assignedUserId,
                    'message' => 'Результат одобрен. Задача завершена.',
                ]);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }
        }

        case 'reject_task_result': {
            apiRequireDirector($user);

            $taskId = apiId($input['task_id'] ?? null);
            $resultId = apiId($input['result_id'] ?? null);
            $comment = apiText($input['comment'] ?? '', 10000);

            if (!$taskId || !$resultId || $comment === '') {
                apiResponse([
                    'ok' => false,
                    'error' => 'Укажите задачу, результат и замечания.',
                ], 400);
            }

            $db->beginTransaction();

            try {
                $task = apiGetTask($db, $taskId, true);

                if (!$task) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Задача не найдена.',
                    ], 404);
                }

                if ($task['status'] !== 'review') {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Задача не находится на проверке.',
                    ], 409);
                }

                $assignment = apiGetAssignment(
                    $db,
                    $taskId,
                    true
                );

                if (!$assignment) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'У задачи нет исполнителя.',
                    ], 409);
                }

                $stmt = $db->prepare(
                    'SELECT id, submitted_by, status
                     FROM arbr_task_results
                     WHERE id = :result_id
                       AND task_id = :task_id
                     LIMIT 1
                     FOR UPDATE'
                );

                $stmt->execute([
                    ':result_id' => $resultId,
                    ':task_id' => $taskId,
                ]);

                $result = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$result) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Результат не найден.',
                    ], 404);
                }

                if (
                    (int)$result['submitted_by']
                    !== (int)$assignment['assigned_user_id']
                ) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Результат не соответствует исполнителю.',
                    ], 409);
                }

                $stmt = $db->prepare(
                    'UPDATE arbr_task_results
                     SET status = "rejected",
                         payload = JSON_SET(
                            COALESCE(payload, JSON_OBJECT()),
                            "$.review_comment",
                            :comment
                         )
                     WHERE id = :id'
                );

                $stmt->execute([
                    ':comment' => $comment,
                    ':id' => $resultId,
                ]);

                $stmt = $db->prepare(
                    'UPDATE arbr_tasks
                     SET status = "work"
                     WHERE id = :id AND status = "review"'
                );

                $stmt->execute([':id' => $taskId]);

                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Не удалось вернуть задачу в работу.'
                    );
                }

                apiHistory(
                    $db,
                    $taskId,
                    $user['id'],
                    'reject_task_result',
                    ['status' => 'review'],
                    [
                        'status' => 'work',
                        'result_id' => $resultId,
                        'comment' => $comment,
                        'assigned_user_id' =>
                            (int)$assignment['assigned_user_id'],
                    ]
                );

                $db->commit();

                apiResponse([
                    'ok' => true,
                    'task_id' => $taskId,
                    'result_id' => $resultId,
                    'status' => 'work',
                    'comment' => $comment,
                    'message' => 'Результат возвращён на доработку.',
                ]);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }
        }

        case 'save_agent': {
            apiRequirePermission($user, 'manage_agents');

            $id = apiId($input['id'] ?? null);
            $name = apiText($input['name'] ?? '', 255);

            if ($name === '') {
                apiResponse([
                    'ok' => false,
                    'error' => 'Укажите название агента.',
                ], 400);
            }

            $params = [
                ':agent_key' => apiText(
                    $input['agent_key'] ?? '',
                    100
                ) ?: null,

                ':name' => $name,

                ':role' => apiText(
                    $input['role'] ?? '',
                    100
                ),

                ':description' => apiText(
                    $input['description'] ?? '',
                    10000
                ),

                ':status' => apiText(
                    $input['status'] ?? 'idle',
                    40
                ),

                ':icon' => apiText(
                    $input['icon'] ?? '',
                    100
                ),

                ':color' => apiText(
                    $input['color'] ?? '',
                    40
                ),

                ':is_builtin' => !empty($input['is_builtin']) ? 1 : 0,

                ':position_x' => is_numeric(
                    $input['position_x'] ?? null
                ) ? (float)$input['position_x'] : 0,

                ':position_y' => is_numeric(
                    $input['position_y'] ?? null
                ) ? (float)$input['position_y'] : 0,

                ':metadata' => apiJsonValue(
                    $input['metadata'] ?? null
                ),
            ];

            if ($id) {
                $params[':id'] = $id;

                $stmt = $db->prepare(
                    'UPDATE arbr_agents
                     SET agent_key = :agent_key,
                         name = :name,
                         role = :role,
                         description = :description,
                         status = :status,
                         icon = :icon,
                         color = :color,
                         is_builtin = :is_builtin,
                         position_x = :position_x,
                         position_y = :position_y,
                         metadata = :metadata
                     WHERE id = :id'
                );

                $stmt->execute($params);
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO arbr_agents
                        (
                            agent_key, name, role, description,
                            status, icon, color, is_builtin,
                            position_x, position_y, metadata
                        )
                     VALUES
                        (
                            :agent_key, :name, :role, :description,
                            :status, :icon, :color, :is_builtin,
                            :position_x, :position_y, :metadata
                        )'
                );

                $stmt->execute($params);
                $id = (int)$db->lastInsertId();
            }

            apiResponse([
                'ok' => true,
                'id' => $id,
            ]);
        }

        case 'delete_agent': {
            apiRequirePermission($user, 'manage_agents');

            $id = apiId($input['id'] ?? null);

            if (!$id) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Не указан агент.',
                ], 400);
            }

            $stmt = $db->prepare(
                'SELECT is_builtin
                 FROM arbr_agents
                 WHERE id = :id
                 LIMIT 1'
            );

            $stmt->execute([':id' => $id]);
            $agent = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$agent) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Агент не найден.',
                ], 404);
            }

            if ((int)$agent['is_builtin'] === 1) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Встроенного агента нельзя удалить.',
                ], 409);
            }

            $stmt = $db->prepare(
                'SELECT COUNT(*)
                 FROM arbr_tasks
                 WHERE assigned_agent_id = :id'
            );

            $stmt->execute([':id' => $id]);

            if ((int)$stmt->fetchColumn() > 0) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Сначала переназначьте задачи агента.',
                ], 409);
            }

            $db->beginTransaction();

            try {
                $stmt = $db->prepare(
                    'DELETE FROM arbr_agent_links
                     WHERE source_agent_id = :id
                        OR target_agent_id = :id'
                );

                $stmt->execute([':id' => $id]);

                // Remove any remaining person-agent rows for this agent.
                $stmt = $db->prepare(
                    'DELETE FROM arbr_user_agent_links WHERE agent_id = :id'
                );
                $stmt->execute([':id' => $id]);

                $stmt = $db->prepare(
                    'DELETE FROM arbr_agents WHERE id = :id'
                );

                $stmt->execute([':id' => $id]);

                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }

            apiResponse(['ok' => true]);
        }

        case 'save_link': {
            apiRequirePermission($user, 'manage_agents');

            $id = apiId($input['id'] ?? null);
            $source = apiId($input['source_agent_id'] ?? null);
            $target = apiId($input['target_agent_id'] ?? null);

            if (!$source || !$target || $source === $target) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Укажите два разных узла.',
                ], 400);
            }

            if (
                !apiGetAgent($db, $source)
                || !apiGetAgent($db, $target)
            ) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Один из агентов не найден.',
                ], 404);
            }

            $params = [
                ':source' => $source,
                ':target' => $target,
                ':type' => apiText(
                    $input['link_type'] ?? 'default',
                    100
                ),
                ':metadata' => apiJsonValue(
                    $input['metadata'] ?? null
                ),
            ];

            if ($id) {
                $params[':id'] = $id;

                $stmt = $db->prepare(
                    'UPDATE arbr_agent_links
                     SET source_agent_id = :source,
                         target_agent_id = :target,
                         link_type = :type,
                         metadata = :metadata
                     WHERE id = :id'
                );

                $stmt->execute($params);
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO arbr_agent_links
                        (
                            source_agent_id, target_agent_id,
                            link_type, metadata
                        )
                     VALUES
                        (:source, :target, :type, :metadata)'
                );

                $stmt->execute($params);
                $id = (int)$db->lastInsertId();
            }

            apiResponse([
                'ok' => true,
                'id' => $id,
            ]);
        }

        case 'delete_link': {
            apiRequirePermission($user, 'manage_agents');

            $id = apiId($input['id'] ?? null);

            if (!$id) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Не указана связь.',
                ], 400);
            }

            $stmt = $db->prepare(
                'DELETE FROM arbr_agent_links WHERE id = :id'
            );

            $stmt->execute([':id' => $id]);

            apiResponse(['ok' => true]);
        }

        case 'sync_agent_links': {
            apiRequireDirector($user);

            $agentId = apiId($input['agent_id'] ?? null);
            $targetValues = $input['target_ids'] ?? null;

            if (!$agentId || !is_array($targetValues)) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Укажите агента и список связанных агентов.',
                ], 400);
            }

            if (!apiGetAgent($db, $agentId)) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Агент не найден.',
                ], 404);
            }

            if (count($targetValues) > 100) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Слишком много связей.',
                ], 400);
            }

            $targetIds = [];
            foreach ($targetValues as $value) {
                $targetId = apiId($value);
                if (!$targetId || $targetId === $agentId) {
                    apiResponse([
                        'ok' => false,
                        'error' => 'В списке связей обнаружен недопустимый агент.',
                    ], 400);
                }
                $targetIds[$targetId] = $targetId;
            }
            $targetIds = array_values($targetIds);

            if ($targetIds) {
                $checkAgent = $db->prepare(
                    'SELECT id FROM arbr_agents WHERE id = :id LIMIT 1'
                );
                foreach ($targetIds as $targetId) {
                    $checkAgent->execute([':id' => $targetId]);
                    if (!$checkAgent->fetchColumn()) {
                        apiResponse([
                            'ok' => false,
                            'error' => 'Один из выбранных агентов не найден.',
                        ], 404);
                    }
                }
            }

            $db->beginTransaction();
            try {
                // Меняем только связи выбранного агента. Связи остальных узлов сохраняются.
                $deleteLinks = $db->prepare(
                    'DELETE FROM arbr_agent_links
                     WHERE source_agent_id = :source_id
                        OR target_agent_id = :target_id'
                );
                $deleteLinks->execute([
                    ':source_id' => $agentId,
                    ':target_id' => $agentId,
                ]);

                if ($targetIds) {
                    $insertLink = $db->prepare(
                        'INSERT INTO arbr_agent_links
                            (source_agent_id, target_agent_id, link_type, metadata)
                         VALUES
                            (:source_id, :target_id, "related", JSON_OBJECT())'
                    );

                    foreach ($targetIds as $targetId) {
                        // Сохраняем двустороннюю связь, как в существующей сети ARBR.
                        $insertLink->execute([
                            ':source_id' => $agentId,
                            ':target_id' => $targetId,
                        ]);
                        $insertLink->execute([
                            ':source_id' => $targetId,
                            ':target_id' => $agentId,
                        ]);
                    }
                }

                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }

            apiResponse([
                'ok' => true,
                'agent_id' => $agentId,
                'linked_count' => count($targetIds),
            ]);
        }

        case 'save_task': {
            $isDirector = apiIsDirector($user);
            $isAdmin = apiIsAdmin($user);
            if (!$isAdmin) {
                apiRequireDirector($user);
            }

            $id = apiId($input['id'] ?? null);
            $title = apiText($input['title'] ?? '', 255);
            $status = apiText($input['status'] ?? 'new', 40);
            $managementReportId = apiId($input['management_report_id'] ?? null);

            // Администратор создаёт только новые задачи на основании одобренного отчёта.
            // Редактирование, переназначение и изменение статусов остаются полномочием директора.
            if (!$isDirector) {
                if ($id || $status !== 'new' || !$managementReportId) {
                    apiResponse([
                        'ok' => false,
                        'error' => 'Администратор может создавать только новые задачи по одобренному управленческому отчёту.',
                    ], 403);
                }
            }

            if ($managementReportId) {
                $reportCheck = $db->prepare(
                    'SELECT id FROM arbr_management_reports
                     WHERE id = :id AND status = "approved"
                     LIMIT 1'
                );
                $reportCheck->execute([':id' => $managementReportId]);
                if (!$reportCheck->fetchColumn()) {
                    apiResponse([
                        'ok' => false,
                        'error' => 'Задачу можно связать только с одобренным управленческим отчётом.',
                    ], 409);
                }
            }

            if ($title === '') {
                apiResponse([
                    'ok' => false,
                    'error' => 'Укажите название задачи.',
                ], 400);
            }

            if (!in_array(
                $status,
                ['new', 'work', 'review', 'done'],
                true
            )) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Недопустимый статус задачи.',
                ], 400);
            }

            $agentId = apiId(
                $input['assigned_agent_id'] ?? null
            );

            if (!$agentId) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Выберите агента для задачи.',
                ], 400);
            }

            if (!apiGetAgent($db, $agentId)) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Агент не найден.',
                ], 404);
            }

            $taskData = [
                ':title' => $title,

                ':description' => apiText(
                    $input['description'] ?? '',
                    20000
                ),

                ':status' => $status,

                ':priority' => apiText(
                    $input['priority'] ?? 'normal',
                    30
                ),

                ':agent_id' => $agentId,
                ':created_by' => $user['id'],

                ':due_at' => apiText(
                    $input['due_at'] ?? '',
                    30
                ) ?: null,

                ':summary' => apiText(
                    $input['result_summary'] ?? '',
                    20000
                ),

                ':payload' => apiJsonValue(
                    $input['payload'] ?? null
                ),
            ];

            $db->beginTransaction();

            try {
                if ($id) {
                    $oldTask = apiGetTask($db, $id, true);

                    if (!$oldTask) {
                        $db->rollBack();
                        apiResponse([
                            'ok' => false,
                            'error' => 'Задача не найдена.',
                        ], 404);
                    }

                    if (
                        in_array(
                            $oldTask['status'],
                            ['work', 'review'],
                            true
                        )
                        && $status !== $oldTask['status']
                    ) {
                        $db->rollBack();
                        apiResponse([
                            'ok' => false,
                            'error' => 'Активную задачу нельзя переводить в другой статус через редактор.',
                        ], 409);
                    }

                    $taskData[':id'] = $id;

                    $stmt = $db->prepare(
                        'UPDATE arbr_tasks
                         SET title = :title,
                             description = :description,
                             status = :status,
                             priority = :priority,
                             assigned_agent_id = :agent_id,
                             created_by = :created_by,
                             due_at = :due_at,
                             result_summary = :summary,
                             payload = :payload
                         WHERE id = :id'
                    );

                    $stmt->execute($taskData);

                    if ($status === 'new' || $status === 'done') {
                        $stmt = $db->prepare(
                            'DELETE FROM arbr_task_assignments
                             WHERE task_id = :id'
                        );

                        $stmt->execute([':id' => $id]);
                    }

                    apiHistory(
                        $db,
                        $id,
                        $user['id'],
                        'save_task',
                        $oldTask,
                        [
                            'title' => $title,
                            'status' => $status,
                            'priority' => $taskData[':priority'],
                            'assigned_agent_id' => $agentId,
                        ]
                    );
                } else {
                    $taskKey = apiText(
                        $input['task_key'] ?? '',
                        100
                    );

                    $stmt = $db->prepare(
                        'INSERT INTO arbr_tasks
                            (
                                task_key, title, description,
                                status, priority, assigned_agent_id,
                                created_by, due_at, result_summary, payload
                            )
                         VALUES
                            (
                                :task_key, :title, :description,
                                :status, :priority, :agent_id,
                                :created_by, :due_at, :summary, :payload
                            )'
                    );

                    $stmt->execute([
                        ':task_key' => $taskKey !== ''
                            ? $taskKey
                            : null,
                        ...$taskData,
                    ]);

                    $id = (int)$db->lastInsertId();

                    if ($managementReportId) {
                        $reportTask = $db->prepare(
                            'INSERT IGNORE INTO arbr_management_report_tasks
                                (report_id, task_id)
                             VALUES
                                (:report_id, :task_id)'
                        );
                        $reportTask->execute([
                            ':report_id' => $managementReportId,
                            ':task_id' => $id,
                        ]);

                        $activePlanStmt = $db->prepare(
                            'SELECT id FROM arbr_strategic_plans
                             WHERE source_report_id = :report_id AND status = "active"
                             ORDER BY id DESC LIMIT 1'
                        );
                        $activePlanStmt->execute([':report_id' => $managementReportId]);
                        $activePlanId = $activePlanStmt->fetchColumn();
                        if ($activePlanId) {
                            $planTask = $db->prepare(
                                'INSERT IGNORE INTO arbr_strategic_plan_tasks
                                    (plan_id, task_id)
                                 VALUES
                                    (:plan_id, :task_id)'
                            );
                            $planTask->execute([
                                ':plan_id' => (int)$activePlanId,
                                ':task_id' => $id,
                            ]);
                        }
                    }

                    apiHistory(
                        $db,
                        $id,
                        $user['id'],
                        'save_task',
                        null,
                        [
                            'title' => $title,
                            'status' => $status,
                            'priority' => $taskData[':priority'],
                            'assigned_agent_id' => $agentId,
                        ]
                    );
                }

                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }

            apiResponse([
                'ok' => true,
                'id' => $id,
            ]);
        }

        case 'delete_task': {
            apiRequireDirector($user);

            $id = apiId($input['id'] ?? null);

            if (!$id) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Не указана задача.',
                ], 400);
            }

            $db->beginTransaction();

            try {
                $task = apiGetTask($db, $id, true);

                if (!$task) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Задача не найдена.',
                    ], 404);
                }

                if (in_array(
                    $task['status'],
                    ['work', 'review'],
                    true
                )) {
                    $db->rollBack();
                    apiResponse([
                        'ok' => false,
                        'error' => 'Нельзя удалить задачу, которая выполняется или находится на проверке.',
                    ], 409);
                }

                arbrWorkspaceDeleteTaskData($db, $id);

                foreach ([
                    'arbr_task_assignments',
                    'arbr_task_results',
                    'arbr_task_history',
                    'arbr_strategic_plan_tasks',
                ] as $table) {
                    $stmt = $db->prepare(
                        "DELETE FROM {$table} WHERE task_id = :id"
                    );

                    $stmt->execute([':id' => $id]);
                }

                $stmt = $db->prepare(
                    'DELETE FROM arbr_tasks WHERE id = :id'
                );

                $stmt->execute([':id' => $id]);

                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                throw $e;
            }

            apiResponse(['ok' => true]);
        }

        case 'delete_result': {
            apiRequireDirector($user);

            $id = apiId($input['id'] ?? null);

            if (!$id) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Не указан результат.',
                ], 400);
            }

            $stmt = $db->prepare(
                'SELECT id, task_id
                 FROM arbr_task_results
                 WHERE id = :id
                 LIMIT 1'
            );

            $stmt->execute([':id' => $id]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$result) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Результат не найден.',
                ], 404);
            }

            $stmt = $db->prepare(
                'SELECT status
                 FROM arbr_tasks
                 WHERE id = :id
                 LIMIT 1'
            );

            $stmt->execute([
                ':id' => (int)$result['task_id'],
            ]);

            $taskStatus = $stmt->fetchColumn();

            if ($taskStatus === 'done') {
                apiResponse([
                    'ok' => false,
                    'error' => 'Нельзя удалять результат завершённой задачи.',
                ], 409);
            }

            $stmt = $db->prepare(
                'DELETE FROM arbr_task_results WHERE id = :id'
            );

            $stmt->execute([':id' => $id]);

            apiResponse(['ok' => true]);
        }

        case 'delete_employee': {
            apiRequireDirector($user);

            $employeeId = apiId($input['user_id'] ?? $input['id'] ?? null);
            if (!$employeeId) {
                apiResponse(['ok' => false, 'error' => 'Не выбран сотрудник.'], 400);
            }

            if ($employeeId === (int)$user['id']) {
                apiResponse(['ok' => false, 'error' => 'Нельзя удалить собственную учётную запись директора.'], 403);
            }

            $db->beginTransaction();
            try {
                $targetStmt = $db->prepare(
                    'SELECT id, username, display_name, role, status
                     FROM arbr_users
                     WHERE id = :id
                     LIMIT 1
                     FOR UPDATE'
                );
                $targetStmt->execute([':id' => $employeeId]);
                $target = $targetStmt->fetch(PDO::FETCH_ASSOC);

                if (!$target) {
                    $db->rollBack();
                    apiResponse(['ok' => false, 'error' => 'Сотрудник не найден.'], 404);
                }

                if (!in_array(
                    strtolower((string)$target['role']),
                    ['employee', 'tester', 'marketer', 'it', 'accountant'],
                    true
                )) {
                    $db->rollBack();
                    apiResponse(['ok' => false, 'error' => 'Удалять можно только учётные записи сотрудников команды.'], 403);
                }

                if ($target['status'] !== 'active') {
                    $db->rollBack();
                    apiResponse(['ok' => false, 'error' => 'Эта учётная запись уже отключена.'], 409);
                }

                // Деактивация сохраняет историю задач и результаты, но запрещает дальнейший вход.
                $deactivate = $db->prepare(
                    'UPDATE arbr_users SET status = "inactive" WHERE id = :id'
                );
                $deactivate->execute([':id' => $employeeId]);

                $cancelRequests = $db->prepare(
                    'UPDATE arbr_password_reset_requests
                     SET status = "cancelled", resolved_by = :director_id,
                         resolved_at = CURRENT_TIMESTAMP
                     WHERE user_id = :user_id AND status = "pending"'
                );
                $cancelRequests->execute([
                    ':director_id' => (int)$user['id'],
                    ':user_id' => $employeeId,
                ]);

                $db->commit();

                apiResponse([
                    'ok' => true,
                    'message' => 'Учётная запись сотрудника отключена. История задач и результаты сохранены.',
                    'user_id' => $employeeId,
                ]);
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }
        }

        case 'create_employee': {
            apiRequireDirector($user);

            $username = apiText($input['username'] ?? '', 64);
            $displayName = apiText($input['display_name'] ?? '', 190);
            $password = (string)($input['password'] ?? '');

            if (!preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Логин должен содержать 3–64 символа: латинские буквы, цифры, точку, дефис или подчёркивание.',
                ], 400);
            }

            if ($displayName === '') {
                apiResponse([
                    'ok' => false,
                    'error' => 'Укажите имя сотрудника.',
                ], 400);
            }

            if (strlen($password) < 12 || strlen($password) > 1024) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Пароль должен содержать не менее 12 символов.',
                ], 400);
            }

            $duplicate = $db->prepare(
                'SELECT id FROM arbr_users WHERE username = :username LIMIT 1'
            );
            $duplicate->execute([':username' => $username]);

            if ($duplicate->fetch(PDO::FETCH_ASSOC)) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Такой логин уже занят. Выберите другой.',
                ], 409);
            }

            /*
             * Не придумываем email сотрудника: учитываем реальную схему БД.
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
                ':table_name' => 'arbr_users',
                ':column_name' => 'email',
            ]);
            $emailColumn = $columnStmt->fetch(PDO::FETCH_ASSOC);

            if (!$emailColumn) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Не удалось определить настройки поля email в arbr_users.',
                ], 500);
            }

            $emailNullable = strtoupper((string)$emailColumn['IS_NULLABLE']) === 'YES';
            $emailHasDefault = $emailColumn['COLUMN_DEFAULT'] !== null;

            if (!$emailNullable && !$emailHasDefault) {
                apiResponse([
                    'ok' => false,
                    'error' => 'В базе данных поле email обязательно. Нельзя создать сотрудника без email, пока схема БД не разрешает NULL или не задаёт значение по умолчанию.',
                ], 422);
            }

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if ($passwordHash === false) {
                apiResponse([
                    'ok' => false,
                    'error' => 'Не удалось безопасно обработать пароль.',
                ], 500);
            }

            try {
                $db->beginTransaction();

                if ($emailNullable) {
                    $insert = $db->prepare(
                        "INSERT INTO arbr_users
                            (username, email, password_hash, display_name, role, status)
                         VALUES
                            (:username, NULL, :password_hash, :display_name, 'employee', 'active')"
                    );
                } else {
                    $insert = $db->prepare(
                        "INSERT INTO arbr_users
                            (username, password_hash, display_name, role, status)
                         VALUES
                            (:username, :password_hash, :display_name, 'employee', 'active')"
                    );
                }

                $insert->execute([
                    ':username' => $username,
                    ':password_hash' => $passwordHash,
                    ':display_name' => $displayName,
                ]);

                $newUserId = (int)$db->lastInsertId();
                $db->commit();

                apiResponse([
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

                if ($e instanceof PDOException && $e->getCode() === '23000') {
                    apiResponse([
                        'ok' => false,
                        'error' => 'Логин уже существует или нарушено ограничение уникальности базы данных.',
                    ], 409);
                }

                throw $e;
            }
        }

        default:
            apiResponse([
                'ok' => false,
                'error' => 'Неизвестное действие API.',
                'action' => $action,
            ], 404);
    }
} catch (Throwable $e) {
    error_log(
        '[ARBR Agent Hub API] '
        . get_class($e)
        . ': '
        . $e->getMessage()
    );

    apiResponse([
        'ok' => false,
        'error' => 'Внутренняя ошибка API. Подробности записаны в журнале сервера.',
    ], 500);
}
