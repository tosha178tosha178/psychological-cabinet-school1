<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/notifications-lib.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
if ($method === 'POST') psyspace_check_same_origin();

function calendar_role(array $user): string {
    $role = strtolower(trim((string)($user['role'] ?? '')));
    // В остальных API кабинета используются оба исторических имени роли администратора.
    if (in_array($role, ['administrator', 'school_admin'], true)) return 'admin';
    return $role;
}
function calendar_parse_datetime($value, bool $required = true): ?string {
    if (!is_string($value) || trim($value) === '') {
        if ($required) psyspace_json(['ok' => false, 'error' => 'date_required'], 400);
        return null;
    }
    $raw = trim($value);
    $date = DateTime::createFromFormat('Y-m-d\TH:i', $raw)
        ?: DateTime::createFromFormat('Y-m-d H:i:s', $raw)
        ?: DateTime::createFromFormat('Y-m-d H:i', $raw);
    if (!$date) psyspace_json(['ok' => false, 'error' => 'invalid_datetime'], 400);
    return $date->format('Y-m-d H:i:s');
}
function calendar_event_access(PDO $pdo, array $user, array $event): bool {
    $role = calendar_role($user);
    $visibility = (string)($event['visibility'] ?? 'private');
    // Администратор управляет всеми записями календаря, включая личные записи других пользователей.
    if ($role === 'admin') return true;
    if ($role === 'psychologist' && $visibility !== 'private') return true;
    if ($visibility === 'shared') return true;
    if ($visibility === 'psychologists') return in_array($role, ['admin', 'psychologist'], true);
    if ($visibility === 'classes') {
        if (in_array($role, ['admin', 'psychologist'], true)) return true;
        if ($role !== 'class_teacher') return false;
        $stmt = $pdo->prepare(
            'SELECT 1 FROM calendar_event_classes ec
             INNER JOIN user_class_access uca ON uca.class_id = ec.class_id
             INNER JOIN classes cl ON cl.id = ec.class_id AND cl.is_active = 1
             WHERE ec.event_id = :event_id AND uca.user_id = :user_id LIMIT 1'
        );
        $stmt->execute(['event_id' => (int)$event['id'], 'user_id' => (int)$user['id']]);
        return (bool)$stmt->fetchColumn();
    }
    return $visibility === 'private' && (int)($event['owner_id'] ?? 0) === (int)$user['id'];
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $role = calendar_role($user);
    if (!in_array($role, ['admin', 'psychologist', 'class_teacher'], true)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    if ($method === 'GET' && session_status() === PHP_SESSION_ACTIVE) session_write_close();

    // Таблица связей обеспечивает адресацию записи выбранным классам без изменения основной таблицы.
    $pdo->exec("CREATE TABLE IF NOT EXISTS calendar_event_classes (
        event_id BIGINT UNSIGNED NOT NULL,
        class_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (event_id, class_id),
        KEY idx_calendar_event_classes_class (class_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Старые установки могли создать visibility как ENUM('private','shared').
    // Расширяем именно тип поля, чтобы новые режимы сохранялись без ручной миграции.
    $visibilityColumn = $pdo->query("SHOW COLUMNS FROM calendar_events LIKE 'visibility'")->fetch(PDO::FETCH_ASSOC);
    $visibilityType = strtolower((string)($visibilityColumn['Type'] ?? ''));
    preg_match('/varchar\\((\\d+)\\)/', $visibilityType, $visibilityLength);
    if ($visibilityColumn && (
        stripos($visibilityType, 'enum(') === 0
        || (isset($visibilityLength[1]) && (int)$visibilityLength[1] < 24)
    )) {
        $pdo->exec("ALTER TABLE calendar_events MODIFY visibility VARCHAR(24) NOT NULL DEFAULT 'private'");
    }

    // Отдельно храним ручное завершение. Автоматическое завершение определяется
    // по календарной дате и не требует фонового cron-задания.
    $completedAtColumn = $pdo->query("SHOW COLUMNS FROM calendar_events LIKE 'completed_at'")->fetch(PDO::FETCH_ASSOC);
    if (!$completedAtColumn) {
        $pdo->exec("ALTER TABLE calendar_events ADD COLUMN completed_at DATETIME NULL DEFAULT NULL");
    }
    $completedByColumn = $pdo->query("SHOW COLUMNS FROM calendar_events LIKE 'completed_by'")->fetch(PDO::FETCH_ASSOC);
    if (!$completedByColumn) {
        $pdo->exec("ALTER TABLE calendar_events ADD COLUMN completed_by BIGINT UNSIGNED NULL DEFAULT NULL");
    }

    if ($method === 'GET') {
        $upcomingOnly = (string)($_GET['upcoming'] ?? '') === '1';
        $analyticsRange = (string)($_GET['analytics'] ?? '') === '1';
        if ($upcomingOnly || $analyticsRange) {
            // Главная использует горизонт 90 дней; аналитика — 365 дней,
            // чтобы не терять заранее запланированные школьные мероприятия.
            $from = new DateTimeImmutable('today');
            $start = $from->format('Y-m-d H:i:s');
            $to = $from->modify($analyticsRange ? '+365 days' : '+90 days')->format('Y-m-d H:i:s');
            $month = $from->format('Y-m');
        } else {
            $month = (string)($_GET['month'] ?? date('Y-m'));
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
                psyspace_json(['ok' => false, 'error' => 'invalid_month'], 400);
            }
            $start = $month . '-01 00:00:00';
            $from = new DateTimeImmutable($start);
            $to = $from->modify('+1 month')->format('Y-m-d H:i:s');
        }

        // Для аналитики учитываем все незавершённые события начиная с сегодняшнего дня:
        // без искусственного ограничения в 365 дней и с учётом мероприятий,
        // которые уже начались, но заканчиваются в будущем.
        $eventDateFilter = $analyticsRange
            ? 'COALESCE(e.end_at, e.start_at) >= :start_at'
            : 'e.start_at >= :start_at AND e.start_at < :end_at';
        $eventStmt = $pdo->prepare(
            "SELECT e.id, e.owner_id, e.visibility, e.title, e.details, e.start_at, e.end_at, e.all_day,
                    e.completed_at, e.completed_by,
                    CASE WHEN e.completed_at IS NOT NULL OR DATE(COALESCE(e.end_at, e.start_at)) < CURDATE()
                         THEN 1 ELSE 0 END AS is_completed,
                    u.full_name AS owner_name,
                    GROUP_CONCAT(ec.class_id ORDER BY ec.class_id SEPARATOR ',') AS visibility_class_ids,
                    GROUP_CONCAT(DISTINCT cl.name ORDER BY cl.name SEPARATOR ',') AS visibility_class_names
             FROM calendar_events e
             INNER JOIN users u ON u.id = e.owner_id
             LEFT JOIN calendar_event_classes ec ON ec.event_id = e.id
             LEFT JOIN classes cl ON cl.id = ec.class_id AND cl.is_active = 1
             WHERE $eventDateFilter
               AND (
                    e.owner_id = :owner_id
                    OR :is_staff_all = 1
                    OR e.visibility = 'shared'
                    OR (e.visibility = 'psychologists' AND :is_staff = 1)
                    OR (e.visibility = 'classes' AND (
                        :is_staff_classes = 1 OR EXISTS (
                            SELECT 1 FROM calendar_event_classes ec2
                            INNER JOIN user_class_access uca ON uca.class_id = ec2.class_id
                            INNER JOIN classes cl2 ON cl2.id = ec2.class_id AND cl2.is_active = 1
                            WHERE ec2.event_id = e.id AND uca.user_id = :class_user_id
                        )
                    ))
               )
             GROUP BY e.id, e.owner_id, e.visibility, e.title, e.details, e.start_at, e.end_at, e.all_day, u.full_name
             ORDER BY e.start_at, e.id"
        );
        $isStaff = in_array($role, ['admin', 'psychologist'], true) ? 1 : 0;
        $eventParams = [
            'start_at' => $start,
            'owner_id' => (int)$user['id'],
            'is_staff' => $isStaff, 'is_staff_classes' => $isStaff,
            'is_staff_all' => $isStaff, 'class_user_id' => (int)$user['id']
        ];
        if (!$analyticsRange) $eventParams['end_at'] = $to;
        $eventStmt->execute($eventParams);
        $events = $eventStmt->fetchAll();
        foreach ($events as &$event) {
            $event['can_complete'] = in_array($role, ['admin', 'psychologist'], true)
                || (int)$event['owner_id'] === (int)$user['id']
                || psyspace_user_has_permission($pdo, $user, 'calendar.complete');
            $event['is_completed'] = (int)($event['is_completed'] ?? 0);
            $rawIds = trim((string)($event['visibility_class_ids'] ?? ''));
            $event['class_ids'] = $rawIds === '' ? [] : array_map('intval', explode(',', $rawIds));
            $rawNames = trim((string)($event['visibility_class_names'] ?? ''));
            $event['class_names'] = $rawNames === '' ? [] : explode(',', $rawNames);
            unset($event['visibility_class_ids'], $event['visibility_class_names']);
        }
        unset($event);
        $classes = [];
        if (in_array($role, ['admin', 'psychologist'], true)) {
            $classes = $pdo->query("SELECT id, name FROM classes WHERE is_active = 1 ORDER BY name")->fetchAll();
        }

        // Две независимые выборки через UNION ALL: каждая использует свой индекс даты.
        // Это надёжнее для первого открытия календаря, чем OR по двум разным столбцам.
        $roleFilter = '';
        $params = [
            'consultation_start' => $start,
            'consultation_end' => $to,
            'desired_start' => $start,
            'desired_end' => $to
        ];
        if ($role === 'class_teacher') {
            // Классный руководитель видит консультации, относящиеся к его классу,
            // независимо от того, кто создал запись или провёл консультацию.
            $roleFilter = ' AND EXISTS (
                SELECT 1
                FROM user_class_access uca
                WHERE uca.class_id = c.class_id
                  AND uca.user_id = :class_teacher_user_id
            )';
            $params['class_teacher_user_id'] = (int)$user['id'];
        }
        $consultationStmt = $pdo->prepare(
            "SELECT c.id, c.class_id, c.subject_type, c.subject_name, c.status,
                    c.desired_datetime, c.consultation_date, c.provider_id, c.requester_id,
                    c.consultation_mode, c.meeting_url,
                    p.full_name AS provider_name, cl.name AS class_name,
                    s.display_name AS student_name
             FROM (
                 SELECT id, class_id, subject_type, subject_name, status,
                        desired_datetime, consultation_date, provider_id, requester_id, student_id,
                        consultation_mode, meeting_url
                 FROM consultations
                 WHERE status IN ('pending','scheduled','completed')
                   AND consultation_date IS NOT NULL
                   AND consultation_date >= :consultation_start
                   AND consultation_date < :consultation_end
                 UNION ALL
                 SELECT id, class_id, subject_type, subject_name, status,
                        desired_datetime, consultation_date, provider_id, requester_id, student_id,
                        consultation_mode, meeting_url
                 FROM consultations
                 WHERE status IN ('pending','scheduled','completed')
                   AND consultation_date IS NULL
                   AND desired_datetime >= :desired_start
                   AND desired_datetime < :desired_end
             ) c
             LEFT JOIN users p ON p.id = c.provider_id
             LEFT JOIN classes cl ON cl.id = c.class_id
             LEFT JOIN students s ON s.id = c.student_id
             WHERE 1=1 $roleFilter
             ORDER BY COALESCE(c.consultation_date, c.desired_datetime), c.id"
        );
        $consultationStmt->execute($params);
        $consultations = $consultationStmt->fetchAll();
        foreach ($consultations as &$item) {
            if ($item['subject_type'] === 'student') {
                $item['participant_label'] = $item['student_name'] ?: 'Учащийся';
            } elseif ($item['subject_type'] === 'parent') {
                $item['participant_label'] = 'Родитель учащегося ' . ($item['student_name'] ?: '');
                // Уточнение, кто именно придёт от семьи, доступно только сотрудникам службы.
                $relation = trim((string)($item['subject_name'] ?? ''));
                if ($role !== 'class_teacher' && $relation !== '') {
                    $item['participant_label'] .= ' · ' . $relation;
                }
            } else {
                $item['participant_label'] = $item['subject_name'] ?: 'Классный руководитель';
            }
            if ($role === 'class_teacher') {
                // Ссылку MAX получает только классный руководитель, создавший эту заявку.
                if ((int)($item['requester_id'] ?? 0) !== (int)$user['id']) unset($item['meeting_url']);
                unset($item['subject_name'], $item['student_name'], $item['requester_id']);
            }
        }
        unset($item);

        // Подсчёт занятости также разделён по индексируемым датам.
        $countStmt = $pdo->prepare(
            "SELECT day_key, SUM(total) AS total
             FROM (
                 SELECT DATE(consultation_date) AS day_key, COUNT(*) AS total
                 FROM consultations
                 WHERE status IN ('pending','scheduled')
                   AND consultation_date IS NOT NULL
                   AND consultation_date >= :count_consultation_start
                   AND consultation_date < :count_consultation_end
                 GROUP BY DATE(consultation_date)
                 UNION ALL
                 SELECT DATE(desired_datetime) AS day_key, COUNT(*) AS total
                 FROM consultations
                 WHERE status IN ('pending','scheduled')
                   AND consultation_date IS NULL
                   AND desired_datetime >= :count_desired_start
                   AND desired_datetime < :count_desired_end
                 GROUP BY DATE(desired_datetime)
             ) calendar_counts
             GROUP BY day_key"
        );
        $countStmt->execute([
            'count_consultation_start' => $start,
            'count_consultation_end' => $to,
            'count_desired_start' => $start,
            'count_desired_end' => $to
        ]);
        $availability = [];
        foreach ($countStmt->fetchAll() as $row) $availability[$row['day_key']] = (int)$row['total'];

        psyspace_json([
            'ok' => true, 'month' => $month, 'events' => $events,
            'consultations' => $consultations, 'availability' => $availability,
            'classes' => $classes, 'role' => $role,
            'scope' => $analyticsRange ? 'analytics_365_days' : ($upcomingOnly ? 'upcoming_90_days' : 'month')
        ]);
    }

    psyspace_require_csrf_header();
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) psyspace_json(['ok' => false, 'error' => 'invalid_json'], 400);
    $action = (string)($input['action'] ?? '');

    if ($action === 'complete') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) psyspace_json(['ok' => false, 'error' => 'invalid_event'], 400);

        $check = $pdo->prepare(
            'SELECT id, owner_id, visibility, completed_at, start_at, end_at
             FROM calendar_events WHERE id = :id LIMIT 1'
        );
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch();
        if (!$existing) psyspace_json(['ok' => false, 'error' => 'event_not_found'], 404);

        $isStaff = in_array($role, ['admin', 'psychologist'], true);
        $isOwner = (int)$existing['owner_id'] === (int)$user['id'];
        $hasPermission = psyspace_user_has_permission($pdo, $user, 'calendar.complete');
        if (!$isStaff && !$isOwner && (!$hasPermission || !calendar_event_access($pdo, $user, $existing))) {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }

        $plannedDay = substr((string)($existing['end_at'] ?: $existing['start_at']), 0, 10);
        if ($existing['completed_at'] !== null || $plannedDay < date('Y-m-d')) {
            psyspace_json(['ok' => false, 'error' => 'event_already_completed'], 409);
        }

        $stmt = $pdo->prepare(
            'UPDATE calendar_events
             SET completed_at = NOW(), completed_by = :completed_by
             WHERE id = :id AND completed_at IS NULL'
        );
        $stmt->execute(['completed_by' => (int)$user['id'], 'id' => (int)$id]);
        if ($stmt->rowCount() < 1) {
            psyspace_json(['ok' => false, 'error' => 'event_already_completed'], 409);
        }
        psyspace_audit($pdo, $user, 'calendar.event_complete', 'calendar_event', (int)$id);
        psyspace_json(['ok' => true, 'id' => (int)$id, 'completed' => true]);
    }

    if ($action === 'create' || $action === 'update') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if ($action === 'update' && (!$id || $id < 1)) psyspace_json(['ok' => false, 'error' => 'invalid_event'], 400);
        $visibility = (string)($input['visibility'] ?? 'private');
        if (!in_array($visibility, ['private', 'shared', 'psychologists', 'classes'], true)) {
            psyspace_json(['ok' => false, 'error' => 'invalid_visibility'], 400);
        }
        $isStaff = in_array($role, ['admin', 'psychologist'], true);
        if ($visibility !== 'private' && !$isStaff) {
            psyspace_json(['ok' => false, 'error' => 'shared_event_forbidden'], 403);
        }
        $classIds = $input['class_ids'] ?? [];
        if (!is_array($classIds)) psyspace_json(['ok' => false, 'error' => 'invalid_classes'], 400);
        $classIds = array_values(array_unique(array_filter(array_map(
            static fn($value) => filter_var($value, FILTER_VALIDATE_INT),
            $classIds
        ), static fn($value) => $value !== false && $value !== null && $value > 0)));
        if ($visibility === 'classes' && count($classIds) === 0) {
            psyspace_json(['ok' => false, 'error' => 'classes_required'], 400);
        }
        if ($visibility !== 'classes') $classIds = [];
        if ($classIds) {
            $placeholders = implode(',', array_fill(0, count($classIds), '?'));
            $classCheck = $pdo->prepare("SELECT COUNT(*) FROM classes WHERE is_active = 1 AND id IN ($placeholders)");
            $classCheck->execute($classIds);
            if ((int)$classCheck->fetchColumn() !== count($classIds)) {
                psyspace_json(['ok' => false, 'error' => 'invalid_classes'], 400);
            }
        }
        $title = trim((string)($input['title'] ?? ''));
        $details = trim((string)($input['details'] ?? ''));
        if ($title === '' || psyspace_text_length($title) > 190 || psyspace_text_length($details) > 4000) {
            psyspace_json(['ok' => false, 'error' => 'invalid_event_text'], 400);
        }
        $startAt = calendar_parse_datetime($input['start_at'] ?? null);
        $endAt = calendar_parse_datetime($input['end_at'] ?? null, false);
        if ($endAt !== null && $endAt <= $startAt) psyspace_json(['ok' => false, 'error' => 'invalid_event_range'], 400);
        $allDay = !empty($input['all_day']) ? 1 : 0;

        if ($action === 'create') {
            $stmt = $pdo->prepare(
                'INSERT INTO calendar_events (owner_id, visibility, title, details, start_at, end_at, all_day)
                 VALUES (:owner_id, :visibility, :title, :details, :start_at, :end_at, :all_day)'
            );
            $stmt->execute([
                'owner_id' => (int)$user['id'], 'visibility' => $visibility, 'title' => $title,
                'details' => $details !== '' ? $details : null, 'start_at' => $startAt,
                'end_at' => $endAt, 'all_day' => $allDay
            ]);
            $eventId = (int)$pdo->lastInsertId();
            if ($classIds) {
                $classInsert = $pdo->prepare('INSERT INTO calendar_event_classes (event_id, class_id) VALUES (:event_id, :class_id)');
                foreach ($classIds as $classId) $classInsert->execute(['event_id' => $eventId, 'class_id' => $classId]);
            }
            psyspace_notify_calendar_event($pdo, $user, $eventId, $visibility, $classIds, $title, $startAt);
            psyspace_audit($pdo, $user, 'calendar.event_create', 'calendar_event', $eventId);
            psyspace_json(['ok' => true, 'id' => $eventId], 201);
        }

        $check = $pdo->prepare('SELECT id, owner_id, visibility FROM calendar_events WHERE id = :id LIMIT 1');
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch();
        if (!$existing || !calendar_event_access($pdo, $user, $existing)) psyspace_json(['ok' => false, 'error' => 'event_not_found'], 404);
        if (!$isStaff && (string)$existing['visibility'] !== 'private') psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        if ($visibility !== 'private' && !$isStaff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $stmt = $pdo->prepare(
            'UPDATE calendar_events SET visibility = :visibility, title = :title, details = :details,
             start_at = :start_at, end_at = :end_at, all_day = :all_day WHERE id = :id'
        );
        $stmt->execute([
            'visibility' => $visibility, 'title' => $title, 'details' => $details !== '' ? $details : null,
            'start_at' => $startAt, 'end_at' => $endAt, 'all_day' => $allDay, 'id' => (int)$id
        ]);
        $pdo->prepare('DELETE FROM calendar_event_classes WHERE event_id = :event_id')->execute(['event_id' => (int)$id]);
        if ($classIds) {
            $classInsert = $pdo->prepare('INSERT INTO calendar_event_classes (event_id, class_id) VALUES (:event_id, :class_id)');
            foreach ($classIds as $classId) $classInsert->execute(['event_id' => (int)$id, 'class_id' => $classId]);
        }
        psyspace_audit($pdo, $user, 'calendar.event_update', 'calendar_event', (int)$id);
        psyspace_json(['ok' => true, 'id' => (int)$id]);
    }

    if ($action === 'delete') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) psyspace_json(['ok' => false, 'error' => 'invalid_event'], 400);
        $check = $pdo->prepare('SELECT id, owner_id, visibility FROM calendar_events WHERE id = :id LIMIT 1');
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch();
        if (!$existing || !calendar_event_access($pdo, $user, $existing)) psyspace_json(['ok' => false, 'error' => 'event_not_found'], 404);
        if (!in_array($role, ['admin', 'psychologist'], true) && (string)$existing['visibility'] !== 'private') {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        // Не позволяем удалить событие, на которое ссылается одобренная заявка
        // на тестирование: иначе заявка останется одобренной, но потеряет запись календаря.
        $linkedRequest = $pdo->prepare(
            "SELECT id FROM testing_requests
             WHERE calendar_event_id = :event_id AND status = 'approved'
             LIMIT 1"
        );
        try {
            $linkedRequest->execute(['event_id' => (int)$id]);
            if ($linkedRequest->fetchColumn()) {
                psyspace_json([
                    'ok' => false,
                    'error' => 'event_linked_to_approved_testing_request',
                    'message' => 'Нельзя удалить событие: оно связано с одобренной заявкой на тестирование.'
                ], 409);
            }
        } catch (PDOException $linkCheckError) {
            // На старых установках таблица заявок может отсутствовать.
            $sqlState = (string)($linkCheckError->errorInfo[0] ?? $linkCheckError->getCode());
            if ($sqlState !== '42S02') throw $linkCheckError;
        }
        $pdo->prepare('DELETE FROM calendar_event_classes WHERE event_id = :event_id')->execute(['event_id' => (int)$id]);
        $stmt = $pdo->prepare('DELETE FROM calendar_events WHERE id = :id');
        $stmt->execute(['id' => (int)$id]);
        psyspace_audit($pdo, $user, 'calendar.event_delete', 'calendar_event', (int)$id);
        psyspace_json(['ok' => true]);
    }

    psyspace_json(['ok' => false, 'error' => 'unknown_action'], 400);
} catch (Throwable $e) {
    error_log('[PsySpace] Calendar API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
