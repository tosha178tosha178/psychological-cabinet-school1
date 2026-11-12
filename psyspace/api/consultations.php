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
            WHERE status IN ('pending','scheduled','completed')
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

function consultation_subject_label(array $row): string {
    if (($row['subject_type'] ?? '') === 'student') return (string)($row['student_name'] ?? 'Учащийся');
    if (($row['subject_type'] ?? '') === 'parent') return 'Родитель учащегося ' . (string)($row['student_name'] ?? '');
    return (string)($row['subject_name'] ?: 'Классный руководитель');
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $staff = consultation_is_staff($user);

    if ($method === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $classId = filter_var($_GET['class_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$classId || $classId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        if (!$staff) consultation_require_teacher($user);
        psyspace_require_class_access($pdo, $user, (int)$classId);

        $providersStmt = $pdo->query(
            "SELECT id, full_name, role FROM users
             WHERE is_active = 1
               AND (role = 'psychologist' OR (role = 'admin' AND REPLACE(REPLACE(full_name, 'ё', 'е'), 'Ё', 'Е') LIKE '%Квачев%'))
             ORDER BY CASE WHEN role = 'psychologist' THEN 0 ELSE 1 END, full_name"
        );
        $providers = $providersStmt->fetchAll();

        if ($staff) {
            $staffFilter = $staff && ($user['role'] ?? '') === 'psychologist' ? ' AND c.provider_id = :provider_id' : '';
            $stmt = $pdo->prepare(
                "SELECT c.*, s.display_name AS student_name, u.full_name AS requester_name,
                        p.full_name AS provider_name
                 FROM consultations c
                 LEFT JOIN students s ON s.id = c.student_id
                 INNER JOIN users u ON u.id = c.requester_id
                 LEFT JOIN users p ON p.id = c.provider_id
                 WHERE c.class_id = :class_id" . $staffFilter . "
                 ORDER BY COALESCE(c.consultation_date, c.desired_datetime, c.created_at) DESC, c.id DESC"
            );
            $staffParams = ['class_id' => (int)$classId];
            if ($staffFilter !== '') $staffParams['provider_id'] = (int)$user['id'];
            $stmt->execute($staffParams);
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
        foreach ($rows as &$row) $row['participant_label'] = consultation_subject_label($row);
        unset($row);

        $ownStmt = $pdo->prepare(
            "SELECT c.id, c.status, c.desired_datetime, c.consultation_date,
                    c.subject_type, c.subject_name, s.display_name AS student_name,
                    p.full_name AS provider_name
             FROM consultations c
             LEFT JOIN students s ON s.id = c.student_id
             LEFT JOIN users p ON p.id = c.provider_id
             WHERE c.class_id = :class_id AND c.requester_id = :requester_id
               AND c.status IN ('pending','scheduled')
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
            if ($subjectName === '' || psyspace_text_length($subjectName) > 190) psyspace_json(['ok' => false, 'error' => 'invalid_parent_name'], 400);
        }
        if ($subjectType === 'teacher') $subjectName = (string)$user['full_name'];

        $providerId = filter_var($input['provider_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$providerId || $providerId < 1) psyspace_json(['ok' => false, 'error' => 'provider_required'], 400);
        if (!consultation_provider_is_allowed($pdo, (int)$providerId)) psyspace_json(['ok' => false, 'error' => 'invalid_provider'], 400);

        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$desired) psyspace_json(['ok' => false, 'error' => 'date_required'], 400);
        $note = trim((string)($input['request_text'] ?? ''));
        if (psyspace_text_length($note) > 4000) psyspace_json(['ok' => false, 'error' => 'request_too_long'], 400);

        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        $newId = 0;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired) >= 2) {
                $capacityFull = true;
                $pdo->rollBack();
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO consultations (class_id, subject_type, student_id, subject_name, requester_id, provider_id, status, desired_datetime, request_text)
                     VALUES (:class_id, :subject_type, :student_id, :subject_name, :requester_id, :provider_id, 'pending', :desired_datetime, :request_text)"
                );
                $stmt->execute([
                    'class_id' => (int)$classId, 'subject_type' => $subjectType, 'student_id' => $studentId,
                    'subject_name' => $subjectName, 'requester_id' => (int)$user['id'],
                    'provider_id' => (int)$providerId, 'desired_datetime' => $desired, 'request_text' => $note !== '' ? $note : null,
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
        psyspace_audit($pdo, $user, 'consultations.request', 'consultation', $newId);
        psyspace_json(['ok' => true, 'id' => $newId], 201);
    }

    if ($action === 'schedule') {
        if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $providerId = filter_var($input['provider_id'] ?? null, FILTER_VALIDATE_INT);
        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$id || !$providerId || !$desired) psyspace_json(['ok' => false, 'error' => 'invalid_schedule'], 400);
        if (!consultation_provider_is_allowed($pdo, (int)$providerId)) psyspace_json(['ok' => false, 'error' => 'invalid_provider'], 400);
        $check = $pdo->prepare("SELECT status, provider_id FROM consultations WHERE id = :id LIMIT 1");
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch();
        if (!$existing || $existing['status'] !== 'pending') psyspace_json(['ok' => false, 'error' => 'request_not_pending'], 409);
        if (($user['role'] ?? '') === 'psychologist' && (int)$existing['provider_id'] !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        if (($user['role'] ?? '') === 'psychologist' && (int)$providerId !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        $scheduleConflict = false;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired, (int)$id) >= 2) {
                $capacityFull = true;
                $pdo->rollBack();
            } else {
                $stmt = $pdo->prepare("UPDATE consultations SET status = 'scheduled', provider_id = :provider_id, desired_datetime = :desired WHERE id = :id AND status = 'pending'");
                $stmt->execute(['provider_id' => (int)$providerId, 'desired' => $desired, 'id' => (int)$id]);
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
        psyspace_audit($pdo, $user, 'consultations.schedule', 'consultation', (int)$id);
        psyspace_json(['ok' => true]);
    }

    if ($action === 'move') {
        if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$id || !$desired) psyspace_json(['ok' => false, 'error' => 'invalid_schedule'], 400);
        $check = $pdo->prepare("SELECT status, provider_id FROM consultations WHERE id = :id LIMIT 1");
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch();
        if (!$existing || !in_array($existing['status'], ['pending','scheduled'], true)) psyspace_json(['ok' => false, 'error' => 'request_not_movable'], 409);
        if (($user['role'] ?? '') === 'psychologist' && (int)$existing['provider_id'] !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired, (int)$id) >= 2) {
                $capacityFull = true;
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
        psyspace_require_class_access($pdo, $user, (int)$classId);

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
              AND DATE(COALESCE(desired_datetime, consultation_date)) = :day";
    $params = ['day' => substr($datetime, 0, 10)];
    if ($excludeId !== null) {
        $sql .= ' AND id <> :exclude_id';
        $params['exclude_id'] = $excludeId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function consultation_subject_label(array $row): string {
    if (($row['subject_type'] ?? '') === 'student') return (string)($row['student_name'] ?? 'Учащийся');
    if (($row['subject_type'] ?? '') === 'parent') return 'Родитель учащегося ' . (string)($row['student_name'] ?? '');
    return (string)($row['subject_name'] ?: 'Классный руководитель');
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $staff = consultation_is_staff($user);

    if ($method === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $classId = filter_var($_GET['class_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$classId || $classId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        if (!$staff) consultation_require_teacher($user);
        psyspace_require_class_access($pdo, $user, (int)$classId);

        $providersStmt = $pdo->query(
            "SELECT id, full_name, role FROM users
             WHERE is_active = 1
               AND (role = 'psychologist' OR (role = 'admin' AND REPLACE(REPLACE(full_name, 'ё', 'е'), 'Ё', 'Е') LIKE '%Квачев%'))
             ORDER BY CASE WHEN role = 'psychologist' THEN 0 ELSE 1 END, full_name"
        );
        $providers = $providersStmt->fetchAll();

        if ($staff) {
            $staffFilter = $staff && ($user['role'] ?? '') === 'psychologist' ? ' AND c.provider_id = :provider_id' : '';
            $stmt = $pdo->prepare(
                "SELECT c.*, s.display_name AS student_name, u.full_name AS requester_name,
                        p.full_name AS provider_name
                 FROM consultations c
                 LEFT JOIN students s ON s.id = c.student_id
                 INNER JOIN users u ON u.id = c.requester_id
                 LEFT JOIN users p ON p.id = c.provider_id
                 WHERE c.class_id = :class_id" . $staffFilter . "
                 ORDER BY COALESCE(c.consultation_date, c.desired_datetime, c.created_at) DESC, c.id DESC"
            );
            $staffParams = ['class_id' => (int)$classId];
            if ($staffFilter !== '') $staffParams['provider_id'] = (int)$user['id'];
            $stmt->execute($staffParams);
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
        foreach ($rows as &$row) $row['participant_label'] = consultation_subject_label($row);
        unset($row);

        $ownStmt = $pdo->prepare(
            "SELECT c.id, c.status, c.desired_datetime, c.consultation_date,
                    c.subject_type, c.subject_name, s.display_name AS student_name,
                    p.full_name AS provider_name
             FROM consultations c
             LEFT JOIN students s ON s.id = c.student_id
             LEFT JOIN users p ON p.id = c.provider_id
             WHERE c.class_id = :class_id AND c.requester_id = :requester_id
               AND c.status IN ('pending','scheduled')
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
            if ($subjectName === '' || psyspace_text_length($subjectName) > 190) psyspace_json(['ok' => false, 'error' => 'invalid_parent_name'], 400);
        }
        if ($subjectType === 'teacher') $subjectName = (string)$user['full_name'];

        $providerId = filter_var($input['provider_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$providerId || $providerId < 1) psyspace_json(['ok' => false, 'error' => 'provider_required'], 400);
        if (!consultation_provider_is_allowed($pdo, (int)$providerId)) psyspace_json(['ok' => false, 'error' => 'invalid_provider'], 400);

        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$desired) psyspace_json(['ok' => false, 'error' => 'date_required'], 400);
        $note = trim((string)($input['request_text'] ?? ''));
        if (psyspace_text_length($note) > 4000) psyspace_json(['ok' => false, 'error' => 'request_too_long'], 400);

        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        $newId = 0;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired) >= 2) {
                $capacityFull = true;
                $pdo->rollBack();
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO consultations (class_id, subject_type, student_id, subject_name, requester_id, provider_id, status, desired_datetime, request_text)
                     VALUES (:class_id, :subject_type, :student_id, :subject_name, :requester_id, :provider_id, 'pending', :desired_datetime, :request_text)"
                );
                $stmt->execute([
                    'class_id' => (int)$classId, 'subject_type' => $subjectType, 'student_id' => $studentId,
                    'subject_name' => $subjectName, 'requester_id' => (int)$user['id'],
                    'provider_id' => (int)$providerId, 'desired_datetime' => $desired, 'request_text' => $note !== '' ? $note : null,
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
        psyspace_audit($pdo, $user, 'consultations.request', 'consultation', $newId);
        psyspace_json(['ok' => true, 'id' => $newId], 201);
    }

    if ($action === 'schedule') {
        if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $providerId = filter_var($input['provider_id'] ?? null, FILTER_VALIDATE_INT);
        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$id || !$providerId || !$desired) psyspace_json(['ok' => false, 'error' => 'invalid_schedule'], 400);
        if (!consultation_provider_is_allowed($pdo, (int)$providerId)) psyspace_json(['ok' => false, 'error' => 'invalid_provider'], 400);
        $check = $pdo->prepare("SELECT status, provider_id FROM consultations WHERE id = :id LIMIT 1");
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch();
        if (!$existing || $existing['status'] !== 'pending') psyspace_json(['ok' => false, 'error' => 'request_not_pending'], 409);
        if (($user['role'] ?? '') === 'psychologist' && (int)$existing['provider_id'] !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        if (($user['role'] ?? '') === 'psychologist' && (int)$providerId !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired, (int)$id) >= 2) {
                $capacityFull = true;
                $pdo->rollBack();
            } else {
                $stmt = $pdo->prepare("UPDATE consultations SET status = 'scheduled', provider_id = :provider_id, desired_datetime = :desired WHERE id = :id AND status = 'pending'");
                $stmt->execute(['provider_id' => (int)$providerId, 'desired' => $desired, 'id' => (int)$id]);
                if (!$stmt->rowCount()) {
                    $pdo->rollBack();
                    psyspace_json(['ok' => false, 'error' => 'request_not_pending'], 409);
                }
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        } finally {
            consultation_release_day_lock($pdo, $dayLock);
        }
        if ($capacityFull) psyspace_json(['ok' => false, 'error' => 'day_full'], 409);
        psyspace_audit($pdo, $user, 'consultations.schedule', 'consultation', (int)$id);
        psyspace_json(['ok' => true]);
    }

    if ($action === 'move') {
        if (!$staff) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $desired = consultation_datetime((string)($input['desired_datetime'] ?? ''));
        if (!$id || !$desired) psyspace_json(['ok' => false, 'error' => 'invalid_schedule'], 400);
        $check = $pdo->prepare("SELECT status, provider_id FROM consultations WHERE id = :id LIMIT 1");
        $check->execute(['id' => (int)$id]);
        $existing = $check->fetch();
        if (!$existing || !in_array($existing['status'], ['pending','scheduled'], true)) psyspace_json(['ok' => false, 'error' => 'request_not_movable'], 409);
        if (($user['role'] ?? '') === 'psychologist' && (int)$existing['provider_id'] !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $dayLock = consultation_acquire_day_lock($pdo, $desired);
        if ($dayLock === null) psyspace_json(['ok' => false, 'error' => 'calendar_busy'], 503);
        $capacityFull = false;
        try {
            $pdo->beginTransaction();
            if (consultation_day_count($pdo, $desired, (int)$id) >= 2) {
                $capacityFull = true;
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
            if ($subjectName === '' || psyspace_text_length($subjectName) > 190) psyspace_json(['ok' => false, 'error' => 'invalid_parent_name'], 400);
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
                $check = $pdo->prepare("SELECT id, provider_id FROM consultations WHERE id = :id AND class_id = :class_id AND status IN ('pending','scheduled') LIMIT 1");
                $check->execute(['id' => (int)$id, 'class_id' => (int)$classId]);
                $existingRequest = $check->fetch();
                if (!$existingRequest) psyspace_json(['ok' => false, 'error' => 'request_not_found'], 404);
                if (($user['role'] ?? '') === 'psychologist' && (int)$existingRequest['provider_id'] !== (int)$user['id']) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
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
