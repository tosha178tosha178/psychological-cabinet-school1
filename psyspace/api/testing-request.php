<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/method-definitions.php';
require_once __DIR__ . '/method-catalog.php';
require_once __DIR__ . '/notifications-lib.php';

$httpMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($httpMethod, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
if ($httpMethod === 'POST') psyspace_check_same_origin();

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $role = (string)($user['role'] ?? '');
    // Запросить тестирование могут администратор, психолог и классный руководитель.
    if (!in_array($role, ['admin', 'administrator', 'school_admin', 'psychologist', 'class_teacher'], true)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    psyspace_require_permission($pdo, $user, 'diagnostics.view');
    if ($httpMethod === 'GET') {
        if (isset($_GET['inbox']) && (string)$_GET['inbox'] === '1') {
            if (!in_array($role, ['admin', 'administrator', 'school_admin', 'psychologist'], true)) {
                psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
            }
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            // The inbox must also work before the first request has ever been submitted.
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
                KEY idx_testing_requests_status_date (status, start_at),
                KEY idx_testing_requests_requester (requester_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $studentColumn = $pdo->query("SHOW COLUMNS FROM testing_requests LIKE 'student_ids_json'")->fetch(PDO::FETCH_ASSOC);
            if (!$studentColumn) $pdo->exec("ALTER TABLE testing_requests ADD COLUMN student_ids_json LONGTEXT NULL");
            $stmt = $pdo->query(
                "SELECT r.id,r.class_id,r.class_name,r.method_key,r.method_title,r.start_at,r.status,
                        r.student_ids_json,r.decided_by,r.decided_at,r.decision_note,r.calendar_event_id,r.created_at,
                        requester.full_name AS requester_name,decider.full_name AS decider_name
                 FROM testing_requests r
                 LEFT JOIN users requester ON requester.id=r.requester_id
                 LEFT JOIN users decider ON decider.id=r.decided_by
                 ORDER BY CASE WHEN r.status='pending' THEN 0 ELSE 1 END,
                          r.start_at DESC,r.id DESC
                 LIMIT 300"
            );
            $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($requests as &$request) {
                $ids = json_decode((string)($request['student_ids_json'] ?? ''), true);
                $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0))) : [];
                $request['student_ids'] = $ids;
                $request['students'] = [];
                if ($ids) {
                    $marks = implode(',', array_fill(0, count($ids), '?'));
                    $studentsStmt = $pdo->prepare("SELECT id,display_name FROM students WHERE id IN ($marks) ORDER BY display_name");
                    $studentsStmt->execute($ids);
                    $request['students'] = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);
                }
                $request['id'] = (int)$request['id'];
                $request['class_id'] = (int)$request['class_id'];
                $request['calendar_event_id'] = $request['calendar_event_id'] === null ? null : (int)$request['calendar_event_id'];
                unset($request['student_ids_json']);
            }
            unset($request);
            psyspace_json(['ok' => true, 'requests' => $requests, 'total' => count($requests)]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        // Only counts and units are returned to the catalog, never question texts or scoring keys.
        $questionMetadata = static function (string $key, array $questions): array {
            if (count($questions) === 1) {
                $question = reset($questions);
                if (($question['type'] ?? '') === 'answer_sheet') {
                    return ['question_count' => (int)($question['cell_count'] ?? 0), 'question_unit' => 'cell'];
                }
                if (($question['type'] ?? '') === 'tree_positions') {
                    return ['question_count' => 2, 'question_unit' => 'choice'];
                }
            }
            return ['question_count' => count($questions), 'question_unit' => strpos($key, 'raven_spm_') === 0 ? 'task' : 'question'];
        };
        $methods = psyspace_method_catalog_is_visible($pdo, 'sociometry')
            ? [['key' => 'sociometry', 'title' => 'Социометрия', 'question_count' => 4, 'question_unit' => 'question']]
            : [];
        foreach (psyspace_method_definitions() as $key => $definition) {
            if (psyspace_method_catalog_is_visible($pdo, (string)$key)) {
                $methods[] = ['key' => (string)$key, 'title' => (string)$definition['title']] + $questionMetadata((string)$key, $definition['questions']);
            }
        }
        try {
            $customStmt = $pdo->query("SELECT method_key, title, definition_json FROM custom_method_definitions WHERE is_visible = 1 ORDER BY title");
            foreach ($customStmt->fetchAll(PDO::FETCH_ASSOC) as $custom) {
                if (psyspace_method_catalog_is_visible($pdo, (string)$custom['method_key'])) {
                    $definition = json_decode((string)$custom['definition_json'], true);
                    $questions = $definition['questions'] ?? null;
                    $methods[] = ['key' => (string)$custom['method_key'], 'title' => (string)$custom['title']]
                        + (is_array($questions) ? $questionMetadata((string)$custom['method_key'], $questions) : []);
                }
            }
        } catch (PDOException $catalogError) {
            // До установки конструктора пользовательских методик доступны
            // встроенные методики; отсутствие этой таблицы не блокирует запрос.
            $sqlState = (string)($catalogError->errorInfo[0] ?? $catalogError->getCode());
            if ($sqlState !== '42S02') {
                throw $catalogError;
            }
            error_log('[PsySpace] Custom method catalog is not installed; showing built-in methods only.');
        }
        $unique = [];
        foreach ($methods as $item) $unique[$item['key']] = $item;
        psyspace_json(['ok' => true, 'methods' => array_values($unique)]);
    }
    psyspace_require_csrf_header();

    $input = psyspace_read_json();
    $action = (string)($input['action'] ?? '');
    // Удаление заявки доступно только администраторам. Одобренное событие
    // удаляется в той же транзакции, чтобы календарь и заявка не расходились.
    if ($action === 'delete_request') {
        if (!in_array(strtolower(trim($role)), ['admin', 'administrator', 'school_admin'], true)) {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $requestId = filter_var($input['request_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$requestId || $requestId < 1) {
            psyspace_json(['ok' => false, 'error' => 'invalid_request'], 400);
        }
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT id, status, calendar_event_id FROM testing_requests WHERE id = :id LIMIT 1 FOR UPDATE');
            $lock->execute(['id' => (int)$requestId]);
            $request = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$request) {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'request_not_found'], 404);
            }
            $eventId = (int)($request['calendar_event_id'] ?? 0);
            if ($eventId > 0) {
                // Если событие по ошибке связано с другой одобренной заявкой,
                // удаляем только связь текущей заявки, не затрагивая чужое событие.
                $otherLink = $pdo->prepare(
                    "SELECT id FROM testing_requests
                     WHERE calendar_event_id = :event_id AND id <> :request_id
                       AND status = 'approved' LIMIT 1"
                );
                $otherLink->execute(['event_id' => $eventId, 'request_id' => (int)$requestId]);
                if ($otherLink->fetchColumn()) {
                    $pdo->prepare('UPDATE testing_requests SET calendar_event_id = NULL WHERE id = :id')
                        ->execute(['id' => (int)$requestId]);
                } else {
                    $pdo->prepare('DELETE FROM calendar_event_classes WHERE event_id = :event_id')
                        ->execute(['event_id' => $eventId]);
                    $pdo->prepare('DELETE FROM calendar_events WHERE id = :id')
                        ->execute(['id' => $eventId]);
                }
            }
            $pdo->prepare('DELETE FROM testing_requests WHERE id = :id')->execute(['id' => (int)$requestId]);
            $pdo->commit();
        } catch (Throwable $deleteError) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $deleteError;
        }
        psyspace_audit($pdo, $user, 'diagnostics.testing_request_deleted', 'testing_request', (int)$requestId);
        psyspace_json(['ok' => true, 'request_id' => (int)$requestId, 'calendar_event_deleted' => $eventId > 0]);
    }

    if (in_array($action, ['approve', 'reject'], true)) {
        if (!in_array($role, ['admin', 'administrator', 'school_admin', 'psychologist'], true)) {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $requestId = filter_var($input['request_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$requestId || $requestId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_request'], 400);
        $decision = $action === 'approve' ? 'approved' : 'rejected';
        $decisionName = trim((string)($user['full_name'] ?? 'Психологическая служба'));
        if ($decisionName === '') $decisionName = 'Психологическая служба';

        // Схема связей календарного события подготавливается до транзакции.
        if ($decision === 'approved') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS calendar_event_classes (
                event_id BIGINT UNSIGNED NOT NULL,
                class_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (event_id,class_id),
                KEY idx_calendar_event_classes_class (class_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $visibilityColumn = $pdo->query("SHOW COLUMNS FROM calendar_events LIKE 'visibility'")->fetch(PDO::FETCH_ASSOC);
            $visibilityType = strtolower((string)($visibilityColumn['Type'] ?? ''));
            preg_match('/varchar\((\d+)\)/', $visibilityType, $visibilityLength);
            if ($visibilityColumn && (stripos($visibilityType, 'enum(') === 0
                || (isset($visibilityLength[1]) && (int)$visibilityLength[1] < 24))) {
                $pdo->exec("ALTER TABLE calendar_events MODIFY visibility VARCHAR(24) NOT NULL DEFAULT 'private'");
            }
        }

        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare("SELECT * FROM testing_requests WHERE id=:id LIMIT 1 FOR UPDATE");
            $lock->execute(['id' => (int)$requestId]);
            $request = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$request) {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'request_not_found'], 404);
            }
            if ((string)$request['status'] !== 'pending') {
                $pdo->rollBack();
                psyspace_json([
                    'ok' => false, 'error' => 'already_processed',
                    'status' => (string)$request['status']
                ], 409);
            }

            $classId = (int)$request['class_id'];
            $className = (string)$request['class_name'];
            $methodTitle = (string)$request['method_title'];
            $requesterId = (int)$request['requester_id'];
            $startAt = (string)$request['start_at'];
            $studentIds = json_decode((string)($request['student_ids_json'] ?? ''), true);
            $studentIds = is_array($studentIds) ? array_values(array_unique(array_filter(array_map('intval', $studentIds), static fn($id) => $id > 0))) : [];
            $participantNames = [];
            if ($studentIds) {
                $marks = implode(',', array_fill(0, count($studentIds), '?'));
                $studentsStmt = $pdo->prepare("SELECT display_name FROM students WHERE is_active=1 AND id IN ($marks) ORDER BY display_name");
                $studentsStmt->execute($studentIds);
                $participantNames = array_map('strval', $studentsStmt->fetchAll(PDO::FETCH_COLUMN));
            }
            $participantsLabel = $participantNames ? implode(', ', $participantNames) : 'весь класс';
            $eventId = null;
            if ($decision === 'approved') {
                $requesterStmt = $pdo->prepare('SELECT full_name FROM users WHERE id=:id LIMIT 1');
                $requesterStmt->execute(['id' => $requesterId]);
                $requesterName = trim((string)($requesterStmt->fetchColumn() ?: 'Классный руководитель'));
                $details = "Методика: " . $methodTitle
                    . "\nКласс: " . $className
                    . "\nУчастники: " . $participantsLabel
                    . "\nЗапросил: " . $requesterName
                    . "\nПодтвердил: " . $decisionName
                    . "\nСтатус: подтверждено психологической службой.";
                $eventStmt = $pdo->prepare(
                    "INSERT INTO calendar_events (owner_id,visibility,title,details,start_at,end_at,all_day)
                     VALUES (:owner_id,'classes',:title,:details,:start_at,NULL,0)"
                );
                $eventStmt->execute([
                    'owner_id' => (int)$user['id'], 'title' => 'Тестирование · ' . $className,
                    'details' => $details, 'start_at' => $startAt
                ]);
                $eventId = (int)$pdo->lastInsertId();
                $pdo->prepare('INSERT INTO calendar_event_classes (event_id,class_id) VALUES (:event_id,:class_id)')
                    ->execute(['event_id' => $eventId, 'class_id' => $classId]);
            }
            $update = $pdo->prepare(
                "UPDATE testing_requests
                 SET status=:status,decided_by=:decided_by,decided_at=NOW(),calendar_event_id=:event_id
                 WHERE id=:id AND status='pending'"
            );
            $update->execute([
                'status' => $decision, 'decided_by' => (int)$user['id'],
                'event_id' => $eventId, 'id' => (int)$requestId
            ]);
            if ($update->rowCount() !== 1) {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'already_processed'], 409);
            }
            $pdo->commit();
        } catch (Throwable $decisionError) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $decisionError;
        }

        require_once __DIR__ . '/max-lib.php';
        $staffRecipients = psyspace_notification_staff_ids($pdo);
        $teacherRecipients = psyspace_notification_class_teacher_ids($pdo, [$classId]);
        $dateLabel = date('d.m.Y H:i', strtotime($startAt));
        if ($decision === 'approved') {
            $message = 'Запланированное тестирование подтверждено психологом ' . $decisionName
                . '. Класс: ' . $className . ' · Методика: ' . $methodTitle . ' · Участники: ' . $participantsLabel . ' · ' . $dateLabel . '.';
            psyspace_notification_store($pdo, $user, 'testing_request_approved',
                'Тестирование подтверждено', $message, 'calendar', (int)$eventId,
                array_merge($staffRecipients, $teacherRecipients, [$requesterId]));
            $maxMessage = "✅ ЗАЯВКА НА ТЕСТИРОВАНИЕ ОДОБРЕНА\n\nКласс: " . $className
                . "\nМетодика: " . $methodTitle . "\nУчастники: " . $participantsLabel
                . "\nДата: " . $dateLabel . "\nПодтвердил: " . $decisionName;
        } else {
            $message = 'Заявка на тестирование отклонена психологом ' . $decisionName
                . '. Класс: ' . $className . ' · Методика: ' . $methodTitle . ' · Участники: ' . $participantsLabel . ' · ' . $dateLabel . '.';
            psyspace_notification_store($pdo, $user, 'testing_request_rejected',
                'Заявка на тестирование отклонена', $message, 'diagnostics', (int)$requestId,
                array_merge($staffRecipients, [$requesterId]));
            $maxMessage = "❌ ЗАЯВКА НА ТЕСТИРОВАНИЕ ОТКЛОНЕНА\n\nКласс: " . $className
                . "\nМетодика: " . $methodTitle . "\nУчастники: " . $participantsLabel
                . "\nДата: " . $dateLabel . "\nРешение принял: " . $decisionName;
        }
        $teacherMaxStmt = $pdo->prepare('SELECT max_user_id FROM psyspace_max_links WHERE user_id=:id LIMIT 1');
        $teacherMaxStmt->execute(['id' => $requesterId]);
        $teacherMaxId = (int)($teacherMaxStmt->fetchColumn() ?: 0);
        if ($teacherMaxId > 0) psyspace_max_send_user_message($teacherMaxId, $maxMessage);
        $otherMaxStmt = $pdo->prepare(
            "SELECT DISTINCT m.max_user_id FROM psyspace_max_links m
             INNER JOIN users u ON u.id=m.user_id
             WHERE u.is_active=1 AND u.role IN ('admin','administrator','school_admin','psychologist')
               AND u.id<>:decider AND m.max_user_id IS NOT NULL"
        );
        $otherMaxStmt->execute(['decider' => (int)$user['id']]);
        $teamMessage = ($decision === 'approved' ? "✅ ЗАЯВКА УЖЕ ОДОБРЕНА" : "❌ ЗАЯВКА УЖЕ ОТКЛОНЕНА")
            . "\\n\\nКласс: " . $className . "\\nМетодика: " . $methodTitle
            . "\\nРешение принял: " . $decisionName
            . "\\nЗаявка обработана в психологическом кабинете. Повторное действие не требуется.";
        foreach ($otherMaxStmt->fetchAll(PDO::FETCH_COLUMN) as $otherMaxId) {
            psyspace_max_send_user_message((int)$otherMaxId, $teamMessage);
        }

        psyspace_audit($pdo, $user, 'diagnostics.testing_request_' . $decision, 'testing_request', (int)$requestId);
        psyspace_json(['ok' => true, 'request_id' => (int)$requestId, 'status' => $decision, 'decided_by' => $decisionName]);
    }
    // Создавать заявки на тестирование вправе только классные руководители.
    if (strtolower(trim($role)) !== 'class_teacher') {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
    $methodKey = trim((string)($input['method_key'] ?? ''));
    $rawDateTime = trim((string)($input['start_at'] ?? ''));
    if (!$classId || $classId < 1 || $methodKey === '' || strlen($methodKey) > 100) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }
    psyspace_require_class_access($pdo, $user, (int)$classId);
    psyspace_require_method_catalog_visible($pdo, $methodKey);
    if ($methodKey === 'sociometry') {
        $methodTitle = 'Социометрия';
    } else {
        $definition = psyspace_method_definition($pdo, $methodKey);
        if (!$definition || !psyspace_method_catalog_is_visible($pdo, $methodKey)) {
            psyspace_json(['ok' => false, 'error' => 'method_unavailable'], 409);
        }
        $methodTitle = (string)$definition['title'];
    }
    if ($methodTitle === '') psyspace_json(['ok' => false, 'error' => 'method_unavailable'], 409);

    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $rawDateTime);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$dateTime || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $dateTime->format('Y-m-d\\TH:i') !== $rawDateTime) {
        psyspace_json(['ok' => false, 'error' => 'invalid_datetime'], 400);
    }
    if ($dateTime <= new DateTimeImmutable('now')) {
        psyspace_json(['ok' => false, 'error' => 'datetime_in_past'], 400);
    }

    $classStmt = $pdo->prepare('SELECT name FROM classes WHERE id = :id AND is_active = 1 LIMIT 1');
    $classStmt->execute(['id' => (int)$classId]);
    $className = (string)($classStmt->fetchColumn() ?: '');
    if ($className === '') psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);

    $requestedIds = $input['student_ids'] ?? [];
    if (!is_array($requestedIds)) psyspace_json(['ok' => false, 'error' => 'invalid_students'], 400);
    $requestedIds = array_values(array_unique(array_filter(array_map('intval', $requestedIds), static fn($id) => $id > 0)));
    if (count($requestedIds) > 100) psyspace_json(['ok' => false, 'error' => 'too_many_students'], 400);
    $studentNames = [];
    if ($requestedIds) {
        $marks = implode(',', array_fill(0, count($requestedIds), '?'));
        $studentStmt = $pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=? AND s.id IN (' . $marks . ') ORDER BY s.display_name');
        $studentStmt->execute(array_merge([(int)$classId], $requestedIds));
        $students = $studentStmt->fetchAll(PDO::FETCH_ASSOC);
        $validIds = array_map('intval', array_column($students, 'id'));
        $expectedIds = $requestedIds; sort($validIds); sort($expectedIds);
        if ($validIds !== $expectedIds) psyspace_json(['ok' => false, 'error' => 'students_not_in_class'], 400);
        $studentNames = array_map(static fn($row) => (string)$row['display_name'], $students);
    }

    // Заявка хранится отдельно от календаря: неподтверждённые запросы не занимают календарь.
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
        KEY idx_testing_requests_status_date (status, start_at),
        KEY idx_testing_requests_requester (requester_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $studentColumn = $pdo->query("SHOW COLUMNS FROM testing_requests LIKE 'student_ids_json'")->fetch(PDO::FETCH_ASSOC);
    if (!$studentColumn) $pdo->exec("ALTER TABLE testing_requests ADD COLUMN student_ids_json LONGTEXT NULL");

    $startAt = $dateTime->format('Y-m-d H:i:s');
    $token = bin2hex(random_bytes(24));
    $insert = $pdo->prepare(
        "INSERT INTO testing_requests
         (requester_id,class_id,class_name,method_key,method_title,start_at,status,callback_token_hash,student_ids_json)
         VALUES (:requester_id,:class_id,:class_name,:method_key,:method_title,:start_at,'pending',:token_hash,:student_ids_json)"
    );
    $insert->execute([
        'requester_id' => (int)$user['id'], 'class_id' => (int)$classId,
        'class_name' => $className, 'method_key' => $methodKey,
        'method_title' => $methodTitle, 'start_at' => $startAt,
        'token_hash' => hash('sha256', $token),
        'student_ids_json' => $requestedIds ? json_encode($requestedIds, JSON_UNESCAPED_UNICODE) : null
    ]);
    $requestId = (int)$pdo->lastInsertId();

    $requesterName = trim((string)($user['full_name'] ?? 'Классный руководитель'));
    psyspace_notification_store(
        $pdo, $user, 'testing_request_created', 'Новая заявка на тестирование',
        'Класс: ' . $className . ' · Методика: ' . $methodTitle . ' · Участники: ' . ($studentNames ? implode(', ', $studentNames) : 'весь класс') . ' · Желаемое время: ' . $dateTime->format('d.m.Y H:i'),
        'diagnostics', $requestId, psyspace_notification_staff_ids($pdo)
    );

    require_once __DIR__ . '/max-lib.php';
    $maxStmt = $pdo->query(
        "SELECT DISTINCT m.max_user_id FROM psyspace_max_links m
         INNER JOIN users u ON u.id=m.user_id
         WHERE u.is_active=1 AND u.role IN ('admin','administrator','school_admin','psychologist')
           AND m.max_user_id IS NOT NULL"
    );
    $message = "🧠 НОВАЯ ЗАЯВКА НА ТЕСТИРОВАНИЕ\n\n"
        . "Класс: " . $className . "\n"
        . "Методика: " . $methodTitle . "\n"
        . "Участники: " . ($studentNames ? implode(', ', $studentNames) : 'весь класс') . "\n"
        . "Инициатор: " . $requesterName . "\n"
        . "Желаемая дата: " . $dateTime->format('d.m.Y H:i') . "\n\n"
        . "Одобрите или отклоните заявку кнопками ниже. Решение будет видно всем сотрудникам в кабинете.";
    $maxSent = 0;
    foreach ($maxStmt->fetchAll(PDO::FETCH_COLUMN) as $maxUserId) {
        if (psyspace_max_send_testing_request((int)$maxUserId, $message, $requestId, $token)) $maxSent++;
    }

    psyspace_audit($pdo, $user, 'diagnostics.testing_request_created', 'testing_request', $requestId);
    psyspace_json([
        'ok' => true, 'request_id' => $requestId, 'status' => 'pending',
        'class_name' => $className, 'method_title' => $methodTitle,
        'participants' => $studentNames ?: [],
        'date_label' => $dateTime->format('d.m.Y H:i'), 'max_recipients' => $maxSent
    ], 201);
} catch (Throwable $e) {
    error_log('[PsySpace] Testing request failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
