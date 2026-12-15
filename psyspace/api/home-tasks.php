<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
if ($method === 'POST') psyspace_check_same_origin();

function home_tasks_valid_date($value): bool
{
    if (!is_string($value) || !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function home_tasks_role(array $user): string
{
    return (string)($user['role'] ?? '');
}

function home_tasks_completion_map(PDO $pdo, int $userId, string $sourceType, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
    if (!$ids) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT source_id,is_done FROM home_work_task_completions WHERE user_id=? AND source_type=? AND source_id IN ($marks)");
    $stmt->execute(array_merge([$userId, $sourceType], $ids));
    $result = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $result[(int)$row['source_id']] = (bool)$row['is_done'];
    return $result;
}

function home_tasks_testing_items(PDO $pdo, array $user, string $date): array
{
    $role = home_tasks_role($user);
    if (!in_array($role, ['admin', 'administrator', 'school_admin', 'psychologist', 'class_teacher'], true)) return [];
    $userId = (int)$user['id'];
    $items = [];

    // Заявки попадают в работу только после одобрения психологом/администратором.
    // Ответственный — сотрудник, принявший решение; при отсутствии ответственного запись видна психологам.
    try {
        $sql = "SELECT r.id,r.class_id,r.class_name,r.method_title,r.start_at,r.requester_id,r.decided_by,
                       r.student_ids_json,c.name AS current_class_name
                FROM testing_requests r
                LEFT JOIN classes c ON c.id=r.class_id AND c.is_active=1
                WHERE r.status='approved' AND DATE(r.start_at)=:task_date";
        $params = ['task_date' => $date];
        if (in_array($role, ['admin', 'administrator', 'school_admin'], true)) {
            // Администратор видит все подтверждённые заявки.
        } elseif ($role === 'psychologist') {
            $sql .= ' AND (r.decided_by=:user_id OR r.decided_by IS NULL)';
            $params['user_id'] = $userId;
        } else {
            $sql .= ' AND r.requester_id=:user_id
                      AND EXISTS (SELECT 1 FROM user_class_access uca WHERE uca.user_id=:class_user_id AND uca.class_id=r.class_id)';
            $params['user_id'] = $userId;
            $params['class_user_id'] = $userId;
        }
        $sql .= ' ORDER BY r.start_at,r.id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $done = home_tasks_completion_map($pdo, $userId, 'testing_request', array_column($rows, 'id'));
        foreach ($rows as $row) {
            $time = date('H:i', strtotime((string)$row['start_at']));
            $className = (string)($row['current_class_name'] ?: $row['class_name']);
            $items[] = [
                'id' => 'testing_request:' . (int)$row['id'],
                'date' => $date,
                'title' => 'Тестирование · ' . $className . ' · ' . (string)$row['method_title'] . ' · ' . $time,
                'done' => $done[(int)$row['id']] ?? false,
                'source' => 'testing'
            ];
        }
    } catch (PDOException $e) {
        // До первого обращения таблица заявок может отсутствовать на старой установке.
        $state = (string)($e->errorInfo[0] ?? $e->getCode());
        if ($state !== '42S02') throw $e;
    }

    // Самостоятельно запланированные психологом тестирования — календарные записи,
    // явно названные как тестирование. Заявки, уже связанные с calendar_event_id, не дублируем.
    $eventSql = "SELECT e.id,e.owner_id,e.visibility,e.title,e.start_at,
                    GROUP_CONCAT(ec.class_id) AS class_ids
                 FROM calendar_events e
                 LEFT JOIN calendar_event_classes ec ON ec.event_id=e.id
                 WHERE DATE(e.start_at)=:task_date
                   AND LOWER(TRIM(e.title)) LIKE 'тестирование%'
                   AND NOT EXISTS (SELECT 1 FROM testing_requests tr WHERE tr.calendar_event_id=e.id AND tr.status='approved')";
    $eventParams = ['task_date' => $date];
    if (in_array($role, ['admin', 'administrator', 'school_admin'], true)) {
        // Все календарные тестирования.
    } elseif ($role === 'psychologist') {
        $eventSql .= " AND (e.owner_id=:owner_id OR e.visibility='psychologists' OR e.visibility='shared')";
        $eventParams['owner_id'] = $userId;
    } else {
        $eventSql .= " AND e.visibility='classes'
                       AND EXISTS (SELECT 1 FROM calendar_event_classes ec2
                                   INNER JOIN user_class_access uca ON uca.class_id=ec2.class_id
                                   INNER JOIN classes cl ON cl.id=ec2.class_id AND cl.is_active=1
                                   WHERE ec2.event_id=e.id AND uca.user_id=:class_user_id)";
        $eventParams['class_user_id'] = $userId;
    }
    $eventSql .= ' GROUP BY e.id,e.owner_id,e.visibility,e.title,e.start_at ORDER BY e.start_at,e.id';
    $eventStmt = $pdo->prepare($eventSql);
    $eventStmt->execute($eventParams);
    $eventRows = $eventStmt->fetchAll(PDO::FETCH_ASSOC);
    $eventDone = home_tasks_completion_map($pdo, $userId, 'calendar_testing', array_column($eventRows, 'id'));
    foreach ($eventRows as $row) {
        $items[] = [
            'id' => 'calendar_testing:' . (int)$row['id'],
            'date' => $date,
            'title' => (string)$row['title'] . ' · ' . date('H:i', strtotime((string)$row['start_at'])),
            'done' => $eventDone[(int)$row['id']] ?? false,
            'source' => 'testing'
        ];
    }
    return $items;
}

function home_tasks_consultation_items(PDO $pdo, array $user, string $date): array
{
    $role = home_tasks_role($user);
    if (!in_array($role, ['admin', 'administrator', 'school_admin', 'psychologist', 'class_teacher'], true)) return [];
    $userId = (int)$user['id'];
    $sql = "SELECT c.id,c.class_id,c.subject_type,c.subject_name,c.status,
                   c.desired_datetime,c.consultation_date,c.provider_id,c.requester_id,
                   c.consultation_mode,c.student_id,
                   cl.name AS class_name,s.display_name AS student_name
            FROM consultations c
            LEFT JOIN classes cl ON cl.id=c.class_id
            LEFT JOIN students s ON s.id=c.student_id
            WHERE c.status IN ('pending','scheduled')
              AND DATE(COALESCE(c.consultation_date,c.desired_datetime))=:task_date";
    $params = ['task_date' => $date];
    if ($role === 'class_teacher') {
        $sql .= " AND EXISTS (
                    SELECT 1 FROM user_class_access uca
                    WHERE uca.class_id=c.class_id AND uca.user_id=:user_id
                  )";
        $params['user_id'] = $userId;
    }
    $sql .= ' ORDER BY COALESCE(c.consultation_date,c.desired_datetime),c.id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $done = home_tasks_completion_map($pdo, $userId, 'calendar_consultation', array_column($rows, 'id'));
    $items = [];
    foreach ($rows as $row) {
        $dateTime = (string)($row['consultation_date'] ?: $row['desired_datetime']);
        $participant = trim((string)($row['student_name'] ?: $row['subject_name']));
        $title = 'Консультация: ' . ($participant !== '' ? $participant : 'Участник');
        if (!empty($row['class_name'])) $title .= ' · ' . (string)$row['class_name'];
        $time = strtotime($dateTime);
        if ($time !== false) $title .= ' · ' . date('H:i', $time);
        $items[] = [
            'id' => 'calendar_consultation:' . (int)$row['id'],
            'date' => $date,
            'title' => $title,
            'done' => $done[(int)$row['id']] ?? false,
            'source' => 'calendar-consultation'
        ];
    }
    return $items;
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $userId = (int)$user['id'];

    $pdo->exec("CREATE TABLE IF NOT EXISTS home_work_tasks (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        task_date DATE NOT NULL,
        title VARCHAR(180) NOT NULL,
        is_done TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_home_work_tasks_user_date (user_id, task_date, id),
        KEY idx_home_work_tasks_user_created (user_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Таблица связей календарных событий с классами используется для проверки видимости классному руководителю.
    $pdo->exec("CREATE TABLE IF NOT EXISTS calendar_event_classes (
        event_id BIGINT UNSIGNED NOT NULL,
        class_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (event_id,class_id),
        KEY idx_calendar_event_classes_class (class_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Таблица заявок может ещё не быть создана на старой установке; сохраняем совместимость.
    $pdo->exec("CREATE TABLE IF NOT EXISTS testing_requests (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        requester_id BIGINT UNSIGNED NOT NULL,
        class_id BIGINT UNSIGNED NOT NULL,
        class_name VARCHAR(120) NOT NULL,
        method_key VARCHAR(100) NOT NULL,
        method_title VARCHAR(255) NOT NULL,
        start_at DATETIME NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        callback_token_hash CHAR(64) NOT NULL,
        student_ids_json LONGTEXT NULL,
        decided_by BIGINT UNSIGNED NULL,
        decided_at DATETIME NULL,
        decision_note VARCHAR(500) NULL,
        calendar_event_id BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_testing_requests_status_date (status,start_at),
        KEY idx_testing_requests_requester (requester_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Отметки встроенных тестирований персональны и не меняют статус заявки или календарного события.
    $pdo->exec("CREATE TABLE IF NOT EXISTS home_work_task_completions (
        user_id BIGINT UNSIGNED NOT NULL,
        source_type VARCHAR(32) NOT NULL,
        source_id BIGINT UNSIGNED NOT NULL,
        is_done TINYINT(1) NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id,source_type,source_id),
        KEY idx_home_work_task_completions_source (source_type,source_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if ($method === 'GET') {
        $date = $_GET['date'] ?? '';
        if (!home_tasks_valid_date($date)) psyspace_json(['ok' => false, 'error' => 'invalid_date'], 400);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $stmt = $pdo->prepare(
            'SELECT id, task_date AS date, title, is_done AS done, created_at, updated_at
             FROM home_work_tasks WHERE user_id = :user_id AND task_date = :task_date ORDER BY id ASC'
        );
        $stmt->execute(['user_id' => $userId, 'task_date' => $date]);
        $tasks = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($tasks as &$task) {
            $task['id'] = (int)$task['id'];
            $task['done'] = (bool)$task['done'];
            $task['source'] = 'personal';
        }
        unset($task);
        $tasks = array_merge(
            $tasks,
            home_tasks_testing_items($pdo, $user, $date),
            home_tasks_consultation_items($pdo, $user, $date)
        );
        psyspace_json(['ok' => true, 'tasks' => $tasks, 'date' => $date]);
    }

    $input = psyspace_read_json();
    psyspace_require_csrf_header();
    $action = (string)($input['action'] ?? '');

    if ($action === 'create') {
        $date = $input['date'] ?? null;
        $title = isset($input['title']) && is_string($input['title']) ? trim($input['title']) : '';
        $length = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title);
        if (!home_tasks_valid_date($date)) psyspace_json(['ok' => false, 'error' => 'invalid_date'], 400);
        if ($title === '' || $length > 180) psyspace_json(['ok' => false, 'error' => 'invalid_title'], 400);
        $stmt = $pdo->prepare('INSERT INTO home_work_tasks (user_id,task_date,title) VALUES (:user_id,:task_date,:title)');
        $stmt->execute(['user_id' => $userId, 'task_date' => $date, 'title' => $title]);
        psyspace_json(['ok' => true, 'task' => ['id' => (int)$pdo->lastInsertId(), 'date' => $date, 'title' => $title, 'done' => false]], 201);
    }

    $taskIdRaw = (string)($input['id'] ?? '');
    if (preg_match('/^(testing_request|calendar_testing|calendar_consultation):(\\d+)$/', $taskIdRaw, $match)) {
        if ($action !== 'toggle') psyspace_json(['ok' => false, 'error' => 'source_task_read_only'], 403);
        $sourceType = $match[1];
        $sourceId = (int)$match[2];
        if ($sourceId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_task'], 400);
        $date = (string)($input['date'] ?? '');
        if (!home_tasks_valid_date($date)) psyspace_json(['ok' => false, 'error' => 'invalid_date'], 400);
        $visible = false;
        $visibleItems = $sourceType === 'calendar_consultation'
            ? home_tasks_consultation_items($pdo, $user, $date)
            : home_tasks_testing_items($pdo, $user, $date);
        foreach ($visibleItems as $item) {
            if ($item['id'] === $taskIdRaw) { $visible = true; break; }
        }
        if (!$visible) psyspace_json(['ok' => false, 'error' => 'task_not_found'], 404);
        $done = filter_var($input['done'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($done === null) psyspace_json(['ok' => false, 'error' => 'invalid_done'], 400);
        $stmt = $pdo->prepare(
            'INSERT INTO home_work_task_completions (user_id,source_type,source_id,is_done)
             VALUES (:user_id,:source_type,:source_id,:is_done)
             ON DUPLICATE KEY UPDATE is_done=VALUES(is_done),updated_at=CURRENT_TIMESTAMP'
        );
        $stmt->execute(['user_id'=>$userId,'source_type'=>$sourceType,'source_id'=>$sourceId,'is_done'=>$done?1:0]);
        psyspace_json(['ok'=>true,'id'=>$taskIdRaw,'done'=>$done]);
    }

    $taskId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$taskId || $taskId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_task'], 400);
    if ($action === 'toggle') {
        $done = filter_var($input['done'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($done === null) psyspace_json(['ok' => false, 'error' => 'invalid_done'], 400);
        $stmt = $pdo->prepare('UPDATE home_work_tasks SET is_done=:is_done WHERE id=:id AND user_id=:user_id');
        $stmt->execute(['is_done'=>$done?1:0,'id'=>$taskId,'user_id'=>$userId]);
        if ($stmt->rowCount() === 0) {
            $check = $pdo->prepare('SELECT 1 FROM home_work_tasks WHERE id=:id AND user_id=:user_id LIMIT 1');
            $check->execute(['id'=>$taskId,'user_id'=>$userId]);
            if (!$check->fetchColumn()) psyspace_json(['ok'=>false,'error'=>'task_not_found'],404);
        }
        psyspace_json(['ok'=>true,'id'=>$taskId,'done'=>$done]);
    }
    if ($action === 'delete') {
        $stmt = $pdo->prepare('DELETE FROM home_work_tasks WHERE id=:id AND user_id=:user_id');
        $stmt->execute(['id'=>$taskId,'user_id'=>$userId]);
        if ($stmt->rowCount() !== 1) psyspace_json(['ok'=>false,'error'=>'task_not_found'],404);
        psyspace_json(['ok'=>true,'id'=>$taskId,'deleted'=>true]);
    }
    psyspace_json(['ok'=>false,'error'=>'unknown_action'],400);
} catch (Throwable $e) {
    error_log('[PsySpace] Home tasks API failure: ' . $e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
