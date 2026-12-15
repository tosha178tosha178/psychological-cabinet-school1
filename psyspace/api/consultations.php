<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/notifications-lib.php';
require_once __DIR__ . '/max-lib.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
if ($method === 'POST') psyspace_check_same_origin();

function consultation_is_staff(array $user): bool {
    return in_array((string)($user['role'] ?? ''), ['admin', 'psychologist'], true);
}
function consultation_require_teacher(array $user): void {
    if (($user['role'] ?? '') !== 'class_teacher') {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
}
function consultation_provider_is_allowed(PDO $pdo, int $providerId): bool {
    $stmt = $pdo->prepare(
        "SELECT id FROM users WHERE id = :id AND is_active = 1
         AND (role = 'psychologist' OR (role = 'admin' AND REPLACE(REPLACE(full_name, 'ё', 'е'), 'Ё', 'Е') LIKE '%Квачев%'))
         LIMIT 1"
    );
    $stmt->execute(['id' => $providerId]);
    return (bool)$stmt->fetchColumn();
}
function consultation_datetime(?string $value): ?string {
    if ($value === null || trim($value) === '') return null;
    $value = trim($value);
    $date = DateTime::createFromFormat('Y-m-d\TH:i', $value)
        ?: DateTime::createFromFormat('Y-m-d H:i:s', $value)
        ?: DateTime::createFromFormat('Y-m-d H:i', $value);
    if (!$date) psyspace_json(['ok' => false, 'error' => 'invalid_datetime'], 400);
    return $date->format('Y-m-d H:i:s');
}

function consultation_acquire_day_lock(PDO $pdo, string $datetime): ?string {
    $day = substr($datetime, 0, 10);
    $lockName = 'psyspace_consultation_' . substr(hash('sha256', $day), 0, 40);
    $stmt = $pdo->prepare('SELECT GET_LOCK(:lock_name, 8)');
    $stmt->execute(['lock_name' => $lockName]);
    return (int)$stmt->fetchColumn() === 1 ? $lockName : null;
}
function consultation_release_day_lock(PDO $pdo, ?string $lockName): void {
    if ($lockName === null) return;
    try {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $stmt->execute(['lock_name' => $lockName]);
    } catch (Throwable $e) {
        error_log('[PsySpace] Consultation day lock release failed: ' . $e->getMessage());
    }
}
function consultation_day_count(PDO $pdo, string $datetime, ?int $excludeId = null): int {
    $sql = "SELECT COUNT(*) FROM consultations
            WHERE status IN ('pending','scheduled')
              AND DATE(COALESCE(consultation_date, desired_datetime)) = :day";
    $params = ['day' => substr($datetime, 0, 10)];
    if ($excludeId !== null) {
        $sql .= ' AND id <> :exclude_id';
        $params['exclude_id'] = $excludeId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/** Проверяет 30-минутный интервал психолога по консультациям и его календарю. */
function consultation_slot_is_free(PDO $pdo, int $providerId, string $datetime, int $classId, ?int $excludeId = null): bool {
    $start = new DateTimeImmutable($datetime);
    if ($start <= new DateTimeImmutable()) return false;
    $startText = $start->format('Y-m-d H:i:s');
    $endText = $start->modify('+30 minutes')->format('Y-m-d H:i:s');
    $day = $start->format('Y-m-d');

    $excludeSql = $excludeId !== null ? ' AND id <> :exclude_id' : '';
    $consultationStmt = $pdo->prepare(
        "SELECT id FROM consultations
         WHERE provider_id = :provider_id
           AND status IN ('pending','scheduled')
           AND desired_datetime < :slot_end
           AND DATE_ADD(desired_datetime, INTERVAL 30 MINUTE) > :slot_start"
         . $excludeSql . " LIMIT 1"
    );
    $consultationParams = [
        'provider_id' => $providerId,
        'slot_end' => $endText,
        'slot_start' => $startText
    ];
    if ($excludeId !== null) $consultationParams['exclude_id'] = $excludeId;
    $consultationStmt->execute($consultationParams);
    if ($consultationStmt->fetchColumn()) return false;

    $eventStmt = $pdo->prepare(
        "SELECT e.id
         FROM calendar_events e
         WHERE e.start_at < :event_slot_end
           AND (
                (e.all_day = 1 AND DATE(e.start_at) <= :event_day_start AND DATE(COALESCE(e.end_at, e.start_at)) >= :event_day_end)
                OR COALESCE(e.end_at, DATE_ADD(e.start_at, INTERVAL 30 MINUTE)) > :event_slot_start
           )
           AND (
                e.owner_id = :provider_owner
                OR e.visibility IN ('shared','psychologists')
                OR (
                    e.visibility = 'classes'
                    AND EXISTS (
                        SELECT 1 FROM calendar_event_classes ec
                        WHERE ec.event_id = e.id AND ec.class_id = :event_class
                    )
                )
           )
         LIMIT 1"
    );
    $eventStmt->execute([
        'event_slot_end' => $endText,
        'event_day_start' => $day,
        'event_day_end' => $day,
        'event_slot_start' => $startText,
        'provider_owner' => $providerId,
        'event_class' => $classId
    ]);
    return !(bool)$eventStmt->fetchColumn();
}

function consultation_subject_label(array $row, bool $showFamilyRelation = true): string {
    if (($row['subject_type'] ?? '') === 'student') return (string)($row['student_name'] ?? 'Учащийся');
    if (($row['subject_type'] ?? '') === 'parent') {
        $label = 'Родитель учащегося ' . (string)($row['student_name'] ?? '');
        $relation = trim((string)($row['subject_name'] ?? ''));
        if ($showFamilyRelation && $relation !== '') $label .= ' · ' . $relation;
        return $label;
    }
    return (string)($row['subject_name'] ?: 'Классный руководитель');
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $staff = consultation_is_staff($user);

    if ($method === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

        // Сводный счётчик главной страницы: сотрудникам службы доступен
        // общий итог, классному руководителю — только по доступным классам.
        if ((string)($_GET['summary'] ?? '') === '1') {
            $classId = isset($_GET['class_id']) ? filter_var($_GET['class_id'], FILTER_VALIDATE_INT) : null;
            if (isset($_GET['class_id']) && (!$classId || $classId < 1)) psyspace_json(['ok'=>false,'error'=>'invalid_class'],400);
            if ($classId !== null) {
                if (!$staff) consultation_require_teacher($user);
                psyspace_require_class_access($pdo, $user, (int)$classId);
                $countStmt = $pdo->prepare("SELECT COUNT(*) FROM consultations c WHERE c.class_id = :class_id AND c.status = 'completed' AND (:is_staff = 1 OR c.subject_type <> 'teacher' OR c.requester_id = :requester_id)");
                $countStmt->execute(['class_id'=>(int)$classId,'is_staff'=>$staff?1:0,'requester_id'=>(int)$user['id']]);
                psyspace_json(['ok'=>true,'total'=>(int)$countStmt->fetchColumn(),'scope'=>'class','class_id'=>(int)$classId]);
            }
            if ($staff) {
                $countStmt = $pdo->query("SELECT COUNT(*) FROM consultations WHERE status = 'completed'");
                psyspace_json(['ok' => true, 'total' => (int)$countStmt->fetchColumn(), 'scope' => 'school']);
            }
            consultation_require_teacher($user);
            $countStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM consultations c
                 INNER JOIN user_class_access uca ON uca.class_id = c.class_id
                 WHERE uca.user_id = :user_id AND c.status = 'completed'
                   AND (c.subject_type <> 'teacher' OR c.requester_id = :requester_id)"
            );
            $countStmt->execute(['user_id'=>(int)$user['id'],'requester_id'=>(int)$user['id']]);
            psyspace_json(['ok'=>true,'total'=>(int)$countStmt->fetchColumn(),'scope'=>'classes']);
        }

        // Общая папка входящих заявок для психологов и администратора.
        // Психолог видит только заявки, адресованные ему; администратор — все ожидающие.
        if ((string)($_GET['requests'] ?? '') === '1') {
            if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
            $sql = "SELECT c.id, c.class_id, c.subject_type, c.student_id, c.subject_name,
                           c.requester_id, c.provider_id, c.status, c.desired_datetime,
                           c.request_text, c.created_at, c.consultation_mode, c.meeting_url,
                           cl.name AS class_name, s.display_name AS student_name,
                           u.full_name AS requester_name, p.full_name AS provider_name
                    FROM consultations c
                    INNER JOIN classes cl ON cl.id = c.class_id
                    LEFT JOIN students s ON s.id = c.student_id
                    INNER JOIN users u ON u.id = c.requester_id
                    LEFT JOIN users p ON p.id = c.provider_id
                    WHERE c.status = 'pending'";
            // Все психологи и администратор видят общий список ожидающих заявок.
            // Право подтвердить заявку отдельно ограничено назначенным психологом или администратором.
            $sql .= ' ORDER BY c.created_at ASC, c.id ASC';
            $requestsStmt = $pdo->query($sql);
            $requests = $requestsStmt->fetchAll();
            foreach ($requests as &$request) {
                if ($request['subject_type'] === 'student') {
                    $request['participant_label'] = $request['student_name'] ?: 'Учащийся';
                } elseif ($request['subject_type'] === 'parent') {
                    $request['participant_label'] = 'Родитель учащегося ' . ($request['student_name'] ?: '');
                    $relation = trim((string)($request['subject_name'] ?? ''));
                    if ($relation !== '') $request['participant_label'] .= ' · ' . $relation;
                } else {
                    $request['participant_label'] = $request['subject_name'] ?: 'Классный руководитель';
                }
            }
            unset($request);
            psyspace_audit($pdo, $user, 'consultations.inbox_list', 'school', null);
            psyspace_json(['ok' => true, 'requests' => $requests, 'total' => count($requests)]);
        }

        if ((string)($_GET['availability'] ?? '') === '1') {
            consultation_require_teacher($user);
            $classId = filter_var($_GET['class_id'] ?? null, FILTER_VALIDATE_INT);
            $providerId = filter_var($_GET['provider_id'] ?? null, FILTER_VALIDATE_INT);
            $day = trim((string)($_GET['date'] ?? ''));
            if (!$classId || $classId < 1 || !$providerId || $providerId < 1 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                psyspace_json(['ok' => false, 'error' => 'invalid_availability_request'], 400);
            }
            psyspace_require_class_access($pdo, $user, (int)$classId);
            if (!consultation_provider_is_allowed($pdo, (int)$providerId)) {
                psyspace_json(['ok' => false, 'error' => 'invalid_provider'], 400);
            }
            // Общий дневной лимит действует на всех психологов и проверяется
            // сервером, чтобы интерфейс не показывал слоты после заполнения двух мест.
            $dayFull = consultation_day_count($pdo, $day . ' 12:00:00') >= 2;
            if ($dayFull) {
                psyspace_json([
                    'ok' => true, 'date' => $day, 'provider_id' => (int)$providerId,
                    'slots' => [], 'day_full' => true
                ]);
            }
            $slots = [];
            for ($minutes = 8 * 60; $minutes <= 18 * 60 - 30; $minutes += 30) {
                $time = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
                if (consultation_slot_is_free($pdo, (int)$providerId, $day . ' ' . $time . ':00', (int)$classId)) {
                    $slots[] = $time;
                }
            }
            psyspace_json(['ok' => true, 'date' => $day, 'provider_id' => (int)$providerId, 'slots' => $slots, 'day_full' => false]);
        }

        $classId = filter_var($_GET['class_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$classId || $classId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        if (!$staff) {
            consultation_require_teacher($user);
            psyspace_require_class_access($pdo, $user, (int)$classId);
        }

        $providersStmt = $pdo->query(
            "SELECT id, full_name, role FROM users
             WHERE is_active = 1
               AND (role = 'psychologist' OR (role = 'admin' AND REPLACE(REPLACE(full_name, 'ё', 'е'), 'Ё', 'Е') LIKE '%Квачев%'))
             ORDER BY CASE WHEN role = 'psychologist' THEN 0 ELSE 1 END, full_name"
        );
        $providers = $providersStmt->fetchAll();

        if ($staff) {
            // Все психологи и администратор видят полный журнал консультаций класса,
            // независимо от того, кто из психологов назначен исполнителем.
            $stmt = $pdo->prepare(
                "SELECT c.*, s.display_name AS student_name, u.full_name AS requester_name,
                        p.full_name AS provider_name
                 FROM consultations c
                 LEFT JOIN students s ON s.id = c.student_id
                 INNER JOIN users u ON u.id = c.requester_id
                 LEFT JOIN users p ON p.id = c.provider_id
                 WHERE c.class_id = :class_id
                 ORDER BY COALESCE(c.consultation_date, c.desired_datetime, c.created_at) DESC, c.id DESC"
            );
            $stmt->execute(['class_id' => (int)$classId]);
            $rows = $stmt->fetchAll();
            foreach ($rows as &$row) $row['participant_label'] = consultation_subject_label($row);
            unset($row);
            psyspace_audit($pdo, $user, 'consultations.staff_list', 'class', (int)$classId);
            psyspace_json(['ok' => true, 'providers' => $providers, 'consultations' => $rows, 'staff' => true]);
        }

        // Классный руководитель получает только факт завершённой консультации:
        // дату, участника и ФИО специалиста. Закрытые поля и путь к файлу не выбираются.
        $stmt = $pdo->prepare(
            "SELECT c.id, c.subject_type, c.consultation_date, c.desired_datetime, c.status,
                    c.requester_id, c.subject_name, s.display_name AS student_name,
                    p.full_name AS provider_name
             FROM consultations c
             LEFT JOIN students s ON s.id = c.student_id
             LEFT JOIN users p ON p.id = c.provider_id
             WHERE c.class_id = :class_id
               AND c.status = 'completed'
               AND (c.subject_type <> 'teacher' OR c.requester_id = :requester_id)
             ORDER BY c.consultation_date DESC, c.id DESC"
        );
        $stmt->execute(['class_id' => (int)$classId, 'requester_id' => (int)$user['id']]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) $row['participant_label'] = consultation_subject_label($row, false);
        unset($row);

        $ownStmt = $pdo->prepare(
            "SELECT c.id, c.status, c.desired_datetime, c.consultation_date,
                    c.subject_type, c.subject_name, c.consultation_mode, c.meeting_url, s.display_name AS student_name,
                    p.full_name AS provider_name
             FROM consultations c
             LEFT JOIN students s ON s.id = c.student_id
             LEFT JOIN users p ON p.id = c.provider_id
             WHERE c.class_id = :class_id AND c.requester_id = :requester_id
               AND c.status IN ('pending','scheduled','cancelled')
             ORDER BY c.created_at DESC"
        );
        $ownStmt->execute(['class_id' => (int)$classId, 'requester_id' => (int)$user['id']]);
        $ownRequests = $ownStmt->fetchAll();
        foreach ($ownRequests as &$row) $row['participant_label'] = consultation_subject_label($row);
        unset($row);

        psyspace_audit($pdo, $user, 'consultations.teacher_list', 'class', (int)$classId);
        psyspace_json(['ok' => true, 'providers' => $providers, 'consultations' => $rows, 'own_requests' => $ownRequests, 'staff' => false]);
    }

    psyspace_require_csrf_header();
    $input = $_POST;
    $action = (string)($input['action'] ?? '');

    if (!$staff && $action !== 'request') psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);

    if ($action === 'delete') {
        if (($user['role'] ?? '') !== 'admin') {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            psyspace_json(['ok' => false, 'error' => 'invalid_consultation'], 400);
        }
        $find = $pdo->prepare('SELECT id, protocol_path FROM consultations WHERE id = :id LIMIT 1');
        $find->execute(['id' => (int)$id]);
        $record = $find->fetch(PDO::FETCH_ASSOC);
        if (!$record) {
            psyspace_json(['ok' => false, 'error' => 'consultation_not_found'], 404);
        }
        $delete = $pdo->prepare('DELETE FROM consultations WHERE id = :id');
        $delete->execute(['id' => (int)$id]);
        if ($delete->rowCount() < 1) {
            psyspace_json(['ok' => false, 'error' => 'consultation_not_found'], 404);
        }
        psyspace_audit($pdo, $user, 'consultations.delete', 'consultation', (int)$id);
        $protocolPath = (string)($record['protocol_path'] ?? '');
        if ($protocolPath !== '' && basename($protocolPath) === $protocolPath) {
            $fullProtocolPath = dirname(__DIR__) . '/private/consultation-protocols/' . $protocolPath;
            if (is_file($fullProtocolPath)) {
                @unlink($fullProtocolPath);
            }
        }
        psyspace_json(['ok' => true, 'id' => (int)$id, 'deleted' => true]);
    }

    if ($action === 'request') {
        consultation_require_teacher($user);
        $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$classId || $classId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        psyspace_require_class_access($pdo, $user, (int)$classId);

        $subjectType = (string)($input['subject_type'] ?? '');
        if (!in_array($subjectType, ['student','teacher','parent'], true)) psyspace_json(['ok' => false, 'error' => 'invalid_subject'], 400);
        $studentId = null;
        $subjectName = null;
        if ($subjectType === 'student' || $subjectType === 'parent') {
            $studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$studentId || $studentId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
            $currentClass = psyspace_student_current_class_id($pdo, (int)$studentId);
            if ($currentClass !== (int)$classId) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        if ($subjectType === 'parent') {
            $subjectName = trim((string)($input['subject_name'] ?? ''));
            if ($subjectName === 'other') $subjectName = trim((string)($input['subject_relation_other'] ?? ''));
            if ($subjectName !== '' && psyspace_text_length($subjectName) > 190) psyspace_json(['ok' => false, 'error' => 'invalid_parent_relation'], 400);
        }
        if ($subjectType === 'teacher') $subjectName = (string)$user['full_name'];

        $providerId = filter_var($input['provider_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$providerId || $providerId < 1) psyspace_json(['ok' => false, 'error' => 'provider_required'], 400);
        if (!consultation_provider_is_allowed($pdo, (int)$providerId)) psyspace_json(['ok' => false, 'error' => 'invalid_provider'], 400);

        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$desired) psyspace_json(['ok' => false, 'error' => 'date_required'], 400);
        $note = trim((string)($input['request_text'] ?? ''));
        if (psyspace_text_length($note) > 4000) psyspace_json(['ok' => false, 'error' => 'request_too_long'], 400);
        $consultationMode = (string)($input['consultation_mode'] ?? 'in_person');
        if (!in_array($consultationMode, ['in_person', 'online'], true)) psyspace_json(['ok' => false, 'error' => 'invalid_consultation_mode'], 400);

        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        $slotConflict = false;
        $newId = 0;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired) >= 2) {
                $capacityFull = true;
                $pdo->rollBack();
            } elseif (!consultation_slot_is_free($pdo, (int)$providerId, $desired, (int)$classId)) {
                $slotConflict = true;
                $pdo->rollBack();
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO consultations (class_id, subject_type, student_id, subject_name, requester_id, provider_id, status, desired_datetime, request_text, consultation_mode)
                     VALUES (:class_id, :subject_type, :student_id, :subject_name, :requester_id, :provider_id, 'pending', :desired_datetime, :request_text, :consultation_mode)"
                );
                $stmt->execute([
                    'class_id' => (int)$classId, 'subject_type' => $subjectType, 'student_id' => $studentId,
                    'subject_name' => $subjectName, 'requester_id' => (int)$user['id'],
                    'provider_id' => (int)$providerId, 'desired_datetime' => $desired, 'request_text' => $note !== '' ? $note : null,
                    'consultation_mode' => $consultationMode,
                ]);
                $newId = (int)$pdo->lastInsertId();
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        } finally {
            consultation_release_day_lock($pdo, $dayLock);
        }
        if ($capacityFull) psyspace_json(['ok' => false, 'error' => 'day_full'], 409);
        if ($slotConflict) psyspace_json(['ok' => false, 'error' => 'slot_taken'], 409);
        psyspace_notify_consultation_request($pdo, $user, $newId, $desired);
        // Дополнительно уведомляем в MAX именно назначенного специалиста, если он привязал аккаунт.
        psyspace_max_notify_consultation_request($pdo, $newId);
        psyspace_audit($pdo, $user, 'consultations.request', 'consultation', $newId);
        psyspace_json(['ok' => true, 'id' => $newId], 201);
    }

    if ($action === 'create_schedule') {
        if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
        $providerId = filter_var($input['provider_id'] ?? null, FILTER_VALIDATE_INT);
        $subjectType = (string)($input['subject_type'] ?? '');
        if (!$classId || $classId < 1 || !$providerId || $providerId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_record'], 400);
        if (!in_array($subjectType, ['student','teacher','parent'], true)) psyspace_json(['ok' => false, 'error' => 'invalid_subject'], 400);
        psyspace_require_class_access($pdo, $user, (int)$classId);
        if (($user['role'] ?? '') === 'psychologist' && (int)$providerId !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        if (!consultation_provider_is_allowed($pdo, (int)$providerId)) psyspace_json(['ok' => false, 'error' => 'invalid_provider'], 400);

        $studentId = null;
        $subjectName = null;
        if ($subjectType === 'student' || $subjectType === 'parent') {
            $studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$studentId || psyspace_student_current_class_id($pdo, (int)$studentId) !== (int)$classId) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
        }
        if ($subjectType === 'parent') {
            $subjectName = trim((string)($input['subject_name'] ?? ''));
            if ($subjectName === 'other') $subjectName = trim((string)($input['subject_relation_other'] ?? ''));
            if ($subjectName !== '' && psyspace_text_length($subjectName) > 190) psyspace_json(['ok' => false, 'error' => 'invalid_parent_relation'], 400);
        }
        if ($subjectType === 'teacher') {
            $subjectName = trim((string)($input['subject_name'] ?? ''));
            if ($subjectName === '' || psyspace_text_length($subjectName) > 190) $subjectName = (string)$user['full_name'];
        }
        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$desired) psyspace_json(['ok' => false, 'error' => 'date_required'], 400);
        $requestText = trim((string)($input['request_text'] ?? ''));
        if ($requestText === '' || psyspace_text_length($requestText) > 12000) psyspace_json(['ok' => false, 'error' => 'request_required'], 400);

        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        $slotConflict = false;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired) >= 2) {
                $capacityFull = true;
                $pdo->rollBack();
            } elseif (!consultation_slot_is_free($pdo, (int)$providerId, $desired, (int)$classId)) {
                $slotConflict = true;
                $pdo->rollBack();
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO consultations (class_id, subject_type, student_id, subject_name, requester_id,
                     provider_id, status, desired_datetime, request_text)
                     VALUES (:class_id, :subject_type, :student_id, :subject_name, :requester_id,
                     :provider_id, 'scheduled', :desired_datetime, :request_text)"
                );
                $stmt->execute([
                    'class_id' => (int)$classId, 'subject_type' => $subjectType, 'student_id' => $studentId,
                    'subject_name' => $subjectName, 'requester_id' => (int)$user['id'],
                    'provider_id' => (int)$providerId, 'desired_datetime' => $desired, 'request_text' => $requestText,
                ]);
                $newId = (int)$pdo->lastInsertId();
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        } finally {
            consultation_release_day_lock($pdo, $dayLock);
        }
        if ($capacityFull) psyspace_json(['ok' => false, 'error' => 'day_full'], 409);
        if ($slotConflict) psyspace_json(['ok' => false, 'error' => 'slot_taken'], 409);
        psyspace_notify_consultation_class($pdo, $user, (int)$classId, $newId, $desired);
        psyspace_audit($pdo, $user, 'consultations.create_schedule', 'consultation', $newId);
        psyspace_json(['ok' => true, 'id' => $newId], 201);
    }

    if ($action === 'reject') {
        if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) psyspace_json(['ok' => false, 'error' => 'invalid_consultation'], 400);
        $check = $pdo->prepare('SELECT id, provider_id, status FROM consultations WHERE id = :id LIMIT 1');
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch(PDO::FETCH_ASSOC);
        if (!$existing || $existing['status'] !== 'pending') psyspace_json(['ok' => false, 'error' => 'request_not_pending'], 409);
        if (($user['role'] ?? '') === 'psychologist' && (int)$existing['provider_id'] !== (int)$user['id']) {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $stmt = $pdo->prepare("UPDATE consultations SET status = 'cancelled' WHERE id = :id AND status = 'pending'");
        $stmt->execute(['id' => (int)$id]);
        if ($stmt->rowCount() < 1) psyspace_json(['ok' => false, 'error' => 'request_not_pending'], 409);
        psyspace_audit($pdo, $user, 'consultations.reject', 'consultation', (int)$id);
        psyspace_json(['ok' => true, 'id' => (int)$id, 'status' => 'cancelled']);
    }

    if ($action === 'schedule') {
        if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $providerId = filter_var($input['provider_id'] ?? null, FILTER_VALIDATE_INT);
        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$id || !$providerId || !$desired) psyspace_json(['ok' => false, 'error' => 'invalid_schedule'], 400);
        if (!consultation_provider_is_allowed($pdo, (int)$providerId)) psyspace_json(['ok' => false, 'error' => 'invalid_provider'], 400);
        $check = $pdo->prepare("SELECT status, provider_id, class_id, consultation_mode FROM consultations WHERE id = :id LIMIT 1");
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch();
        if (!$existing || $existing['status'] !== 'pending') psyspace_json(['ok' => false, 'error' => 'request_not_pending'], 409);
        if (($user['role'] ?? '') === 'psychologist' && (int)$existing['provider_id'] !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        if (($user['role'] ?? '') === 'psychologist' && (int)$providerId !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $meetingUrl = trim((string)($input['meeting_url'] ?? ''));
        if (($existing['consultation_mode'] ?? 'in_person') === 'online') {
            $parts = $meetingUrl !== '' ? parse_url($meetingUrl) : false;
            $host = is_array($parts) ? strtolower((string)($parts['host'] ?? '')) : '';
            $isMaxHost = $host === 'max.ru' || str_ends_with($host, '.max.ru');
            if (!is_array($parts) || strlen($meetingUrl) > 1000 || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || !$isMaxHost || !filter_var($meetingUrl, FILTER_VALIDATE_URL)) {
                psyspace_json(['ok' => false, 'error' => 'invalid_max_link'], 400);
            }
        } else {
            $meetingUrl = '';
        }
        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        $scheduleConflict = false;
        $slotConflict = false;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired, (int)$id) >= 2) {
                $capacityFull = true;
                $pdo->rollBack();
            } elseif (!consultation_slot_is_free($pdo, (int)$providerId, $desired, (int)$existing['class_id'], (int)$id)) {
                $slotConflict = true;
                $pdo->rollBack();
            } else {
                $stmt = $pdo->prepare("UPDATE consultations SET status = 'scheduled', provider_id = :provider_id, desired_datetime = :desired, meeting_url = :meeting_url WHERE id = :id AND status = 'pending'");
                $stmt->execute(['provider_id' => (int)$providerId, 'desired' => $desired, 'meeting_url' => $meetingUrl !== '' ? $meetingUrl : null, 'id' => (int)$id]);
                $scheduleConflict = !$stmt->rowCount();
                if ($scheduleConflict) $pdo->rollBack();
                else $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        } finally {
            consultation_release_day_lock($pdo, $dayLock);
        }
        if ($capacityFull) psyspace_json(['ok' => false, 'error' => 'day_full'], 409);
        if ($scheduleConflict) psyspace_json(['ok' => false, 'error' => 'request_not_pending'], 409);
        if ($slotConflict) psyspace_json(['ok' => false, 'error' => 'slot_taken'], 409);
        // Дополнительные уведомления отправляются после успешного сохранения записи.
        // Сбой MAX не отменяет подтверждение консультации.
        try {
            $requesterStmt = $pdo->prepare('SELECT requester_id FROM consultations WHERE id = :id LIMIT 1');
            $requesterStmt->execute(['id' => (int)$id]);
            $requesterId = (int)$requesterStmt->fetchColumn();
            if ($requesterId > 0) {
                psyspace_notify_user(
                    $pdo, $user, $requesterId,
                    'Заявка на консультацию подтверждена',
                    'Дата и время: ' . date('d.m.Y H:i', strtotime($desired)),
                    'consultations', (int)$id
                );
            }
            psyspace_max_notify_consultation_confirmed($pdo, (int)$id);
        } catch (Throwable $notifyError) {
            error_log('[MAX] Consultation confirmation notification failed.');
        }
        psyspace_audit($pdo, $user, 'consultations.schedule', 'consultation', (int)$id);
        psyspace_json(['ok' => true]);
    }

    if ($action === 'move') {
        if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$id || !$desired) psyspace_json(['ok' => false, 'error' => 'invalid_schedule'], 400);
        $check = $pdo->prepare("SELECT status, provider_id, class_id FROM consultations WHERE id = :id LIMIT 1");
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch();
        if (!$existing || !in_array($existing['status'], ['pending','scheduled'], true)) psyspace_json(['ok' => false, 'error' => 'request_not_movable'], 409);
        if (($user['role'] ?? '') === 'psychologist' && (int)$existing['provider_id'] !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        $slotConflict = false;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired, (int)$id) >= 2) {
                $capacityFull = true;
                $pdo->rollBack();
            } elseif (!consultation_slot_is_free($pdo, (int)$existing['provider_id'], $desired, (int)$existing['class_id'], (int)$id)) {
                $slotConflict = true;
                $pdo->rollBack();
            } else {
                $stmt = $pdo->prepare("UPDATE consultations SET desired_datetime = :desired, status = 'scheduled' WHERE id = :id AND status IN ('pending','scheduled')");
                $stmt->execute(['desired' => $desired, 'id' => (int)$id]);
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        } finally {
            consultation_release_day_lock($pdo, $dayLock);
        }
        if ($capacityFull) psyspace_json(['ok' => false, 'error' => 'day_full'], 409);
        if ($slotConflict) psyspace_json(['ok' => false, 'error' => 'slot_taken'], 409);
        psyspace_audit($pdo, $user, 'consultations.move', 'consultation', (int)$id);
        psyspace_json(['ok' => true]);
    }

if ($action === 'complete') {
        if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
        $providerId = filter_var($input['provider_id'] ?? null, FILTER_VALIDATE_INT);
        $subjectType = (string)($input['subject_type'] ?? '');
        if (!$classId || $classId < 1 || !$providerId || $providerId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_record'], 400);
        if (!in_array($subjectType, ['student','teacher','parent'], true)) psyspace_json(['ok' => false, 'error' => 'invalid_subject'], 400);
        // Психологи могут завершать консультации в любом классе.
        if (($user['role'] ?? '') !== 'psychologist') {
            psyspace_require_class_access($pdo, $user, (int)$classId);
        }

        // Любой психолог может завершить любую консультацию; в записи
        // фиксируется специалист, который фактически оформил результат.
        if (($user['role'] ?? '') === 'psychologist') $providerId = (int)$user['id'];
        if (!consultation_provider_is_allowed($pdo, (int)$providerId)) psyspace_json(['ok' => false, 'error' => 'invalid_provider'], 400);

        $studentId = null;
        $subjectName = null;
        if ($subjectType === 'student' || $subjectType === 'parent') {
            $studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$studentId || psyspace_student_current_class_id($pdo, (int)$studentId) !== (int)$classId) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
        }
        if ($subjectType === 'parent') {
            $subjectName = trim((string)($input['subject_name'] ?? ''));
            if ($subjectName === 'other') $subjectName = trim((string)($input['subject_relation_other'] ?? ''));
            if ($subjectName !== '' && psyspace_text_length($subjectName) > 190) psyspace_json(['ok' => false, 'error' => 'invalid_parent_relation'], 400);
        }
        if ($subjectType === 'teacher') {
            $subjectName = trim((string)($input['subject_name'] ?? ''));
            if ($subjectName === '' || psyspace_text_length($subjectName) > 190) $subjectName = (string)$user['full_name'];
        }

        $date = consultation_datetime((string)($input['consultation_date'] ?? ''));
        if (!$date) psyspace_json(['ok' => false, 'error' => 'date_required'], 400);
        $requestText = trim((string)($input['request_text'] ?? ''));
        $resultText = trim((string)($input['result_text'] ?? ''));
        if ($requestText === '' || psyspace_text_length($requestText) > 12000) psyspace_json(['ok' => false, 'error' => 'request_required'], 400);
        if ($resultText === '' || psyspace_text_length($resultText) > 30000) psyspace_json(['ok' => false, 'error' => 'result_required'], 400);

        $protocolPath = null;
        if (isset($_FILES['protocol']) && (int)($_FILES['protocol']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $file = $_FILES['protocol'];
            if ((int)$file['error'] !== UPLOAD_ERR_OK || (int)$file['size'] < 1 || (int)$file['size'] > 20 * 1024 * 1024) {
                psyspace_json(['ok' => false, 'error' => 'invalid_protocol_file'], 400);
            }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file((string)$file['tmp_name']);
            $extensions = ['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];
            if (!isset($extensions[$mime])) psyspace_json(['ok' => false, 'error' => 'invalid_protocol_type'], 400);
            $storageDir = dirname(__DIR__) . '/private/consultation-protocols';
            if (!is_dir($storageDir) && !mkdir($storageDir, 0700, true) && !is_dir($storageDir)) {
                psyspace_json(['ok' => false, 'error' => 'storage_unavailable'], 500);
            }
            $protocolPath = bin2hex(random_bytes(24)) . '.' . $extensions[$mime];
            if (!move_uploaded_file((string)$file['tmp_name'], $storageDir . '/' . $protocolPath)) {
                psyspace_json(['ok' => false, 'error' => 'protocol_save_failed'], 500);
            }
        }

        try {
            if ($id && $id > 0) {
                $check = $pdo->prepare("SELECT id, provider_id, requester_id FROM consultations WHERE id = :id AND class_id = :class_id AND status IN ('pending','scheduled') LIMIT 1");
                $check->execute(['id' => (int)$id, 'class_id' => (int)$classId]);
                $existingRequest = $check->fetch();
                if (!$existingRequest) psyspace_json(['ok' => false, 'error' => 'request_not_found'], 404);
                // Не ограничиваем оформление только изначально назначенным психологом:
                // консультацию может завершить любой психолог службы.
                $dayLock = consultation_acquire_day_lock($pdo, $date);
                if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
                $capacityFull = false;
                try {
                    $pdo->beginTransaction();
                    if (consultation_day_count($pdo, $date, (int)$id) >= 2) {
                        $capacityFull = true;
                        $pdo->rollBack();
                    } else {
                        $stmt = $pdo->prepare(
                            "UPDATE consultations SET subject_type = :subject_type, student_id = :student_id,
                             subject_name = :subject_name, provider_id = :provider_id, status = 'completed',
                             consultation_date = :consultation_date, request_text = :request_text,
                             result_text = :result_text, protocol_path = COALESCE(:protocol_path, protocol_path)
                             WHERE id = :id AND class_id = :class_id"
                        );
                        $stmt->execute([
                            'subject_type'=>$subjectType,'student_id'=>$studentId,'subject_name'=>$subjectName,
                            'provider_id'=>(int)$providerId,'consultation_date'=>$date,'request_text'=>$requestText,
                            'result_text'=>$resultText,'protocol_path'=>$protocolPath,'id'=>(int)$id,'class_id'=>(int)$classId
                        ]);
                        $pdo->commit();
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                } finally {
                    consultation_release_day_lock($pdo, $dayLock);
                }
                if ($capacityFull) {
                    if ($protocolPath) @unlink(dirname(__DIR__) . '/private/consultation-protocols/' . $protocolPath);
                    psyspace_json(['ok' => false, 'error' => 'day_full'], 409);
                }
                $recordId = (int)$id;
                if ((int)($existingRequest['requester_id'] ?? 0) > 0) {
                    psyspace_notify_user(
                        $pdo, $user, (int)$existingRequest['requester_id'],
                        'Консультация завершена',
                        'Психолог оформил результаты консультации по вашей заявке.',
                        'consultations', $recordId
                    );
                }
            } else {
                $dayLock = consultation_acquire_day_lock($pdo, $date);
                if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
                $capacityFull = false;
                try {
                    $pdo->beginTransaction();
                    if (consultation_day_count($pdo, $date) >= 2) {
                        $capacityFull = true;
                        $pdo->rollBack();
                    } else {
                        $stmt = $pdo->prepare(
                            "INSERT INTO consultations (class_id, subject_type, student_id, subject_name, requester_id,
                             provider_id, status, consultation_date, request_text, result_text, protocol_path)
                             VALUES (:class_id, :subject_type, :student_id, :subject_name, :requester_id,
                             :provider_id, 'completed', :consultation_date, :request_text, :result_text, :protocol_path)"
                        );
                        $stmt->execute([
                            'class_id'=>(int)$classId,'subject_type'=>$subjectType,'student_id'=>$studentId,
                            'subject_name'=>$subjectName,'requester_id'=>(int)$user['id'],'provider_id'=>(int)$providerId,
                            'consultation_date'=>$date,'request_text'=>$requestText,'result_text'=>$resultText,
                            'protocol_path'=>$protocolPath
                        ]);
                        $recordId = (int)$pdo->lastInsertId();
                        $pdo->commit();
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                } finally {
                    consultation_release_day_lock($pdo, $dayLock);
                }
                if ($capacityFull) {
                    if ($protocolPath) @unlink(dirname(__DIR__) . '/private/consultation-protocols/' . $protocolPath);
                    psyspace_json(['ok' => false, 'error' => 'day_full'], 409);
                }
            }
            if (!$id || (int)$id < 1) {
                psyspace_notify_consultation_class($pdo, $user, (int)$classId, $recordId, $date);
            }
            psyspace_audit($pdo, $user, 'consultations.complete', 'consultation', $recordId);
            psyspace_json(['ok' => true, 'id' => $recordId]);
        } catch (Throwable $e) {
            if ($protocolPath) @unlink(dirname(__DIR__) . '/private/consultation-protocols/' . $protocolPath);
            throw $e;
        }
    }

    psyspace_json(['ok' => false, 'error' => 'unknown_action'], 400);
} catch (Throwable $e) {
    error_log('[PsySpace] Consultations API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}