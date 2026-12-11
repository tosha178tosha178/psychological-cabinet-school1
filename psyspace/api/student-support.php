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
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if ($method === 'GET') {
        if (($user['role'] ?? '') === 'class_teacher') {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        psyspace_require_permission($pdo, $user, 'students.view');
        psyspace_require_permission($pdo, $user, 'support.view');
        $studentId = filter_var($_GET['student_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$studentId || $studentId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
        psyspace_require_student_access($pdo, $user, (int)$studentId);
        $stmt = $pdo->prepare('SELECT id, status, request_type, request_description, psychological_profile, start_date, end_date, responsible_user_id, created_at, updated_at FROM student_support WHERE student_id = :id ORDER BY id DESC');
        $stmt->execute(['id' => (int)$studentId]);
        psyspace_audit($pdo, $user, 'support.view', 'student', (int)$studentId);
        psyspace_json(['ok' => true, 'support' => $stmt->fetchAll()]);
    }

    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'support.manage');
    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);
    $supportId = filter_var($input['support_id'] ?? null, FILTER_VALIDATE_INT);
    // Delete one accompaniment record; authorization is limited to support managers.
    if (($input['action'] ?? '') === 'delete') {
        if (!$studentId || $studentId < 1 || !$supportId || $supportId < 1) {
            psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
        }
        psyspace_require_student_access($pdo, $user, (int)$studentId);
        $pdo->beginTransaction();
        $deleteStmt = $pdo->prepare('DELETE FROM student_support WHERE id = :support_id AND student_id = :student_id');
        $deleteStmt->execute(['support_id' => (int)$supportId, 'student_id' => (int)$studentId]);
        if ($deleteStmt->rowCount() !== 1) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
        }
        psyspace_audit($pdo, $user, 'support.delete', 'student', (int)$studentId);
        $pdo->commit();
        psyspace_json(['ok' => true, 'deleted' => true]);
    }
    // Closing a case is a status-only operation: preserve dates, description and profile.
    if (($input['action'] ?? '') === 'close') {
        if (!$studentId || $studentId < 1 || !$supportId || $supportId < 1) {
            psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
        }
        psyspace_require_student_access($pdo, $user, (int)$studentId);
        $pdo->beginTransaction();
        $closeStmt = $pdo->prepare("UPDATE student_support SET status = 'completed' WHERE id = :support_id AND student_id = :student_id");
        $closeStmt->execute(['support_id' => (int)$supportId, 'student_id' => (int)$studentId]);
        if ($closeStmt->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT 1 FROM student_support WHERE id = :support_id AND student_id = :student_id');
            $exists->execute(['support_id' => (int)$supportId, 'student_id' => (int)$studentId]);
            if (!$exists->fetchColumn()) {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
            }
        }
        psyspace_audit($pdo, $user, 'support.close', 'student', (int)$studentId);
        $pdo->commit();
        psyspace_json(['ok' => true, 'status' => 'completed']);
    }
    if (isset($input['support_id']) && $input['support_id'] !== null && $input['support_id'] !== '' && (!$supportId || $supportId < 1)) psyspace_json(['ok' => false, 'error' => 'invalid_support'], 400);
    $status = $input['status'] ?? 'new';
    $requestType = trim((string)($input['request_type'] ?? ''));
    $requestDescription = array_key_exists('request_description', $input) ? trim((string)$input['request_description']) : null;
    $profileProvided = array_key_exists('psychological_profile', $input);
    $profile = $profileProvided ? $input['psychological_profile'] : null;
    $profileJson = null;
    $startDate = $input['start_date'] ?? null;
    $endDate = $input['end_date'] ?? null;
    if (!$studentId || $studentId < 1 || !in_array($status, ['new', 'in_progress', 'completed', 'archived'], true) || psyspace_text_length($requestType) > 150 || ($requestDescription !== null && psyspace_text_length($requestDescription) > 10000)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }
    if (array_key_exists('request_type', $input) && !is_string($input['request_type'])) psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    if (array_key_exists('request_description', $input) && !is_string($input['request_description'])) psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    if ($profileProvided) {
        $profileKeys = ['peer_relations', 'group_position', 'communication', 'emotional_state', 'behavior', 'motivation', 'adaptation'];
        $allowedProfileKeys = array_merge($profileKeys, ['resources', 'notes']);
        $allowedValues = ['good', 'some_difficulties', 'significant_difficulties', 'unknown'];
        if (!is_array($profile) || array_diff($profileKeys, array_keys($profile)) || array_diff(array_keys($profile), $allowedProfileKeys)) psyspace_json(['ok' => false, 'error' => 'invalid_profile'], 400);
        foreach ($profileKeys as $key) {
            if (!is_string($profile[$key]) || !in_array($profile[$key], $allowedValues, true)) psyspace_json(['ok' => false, 'error' => 'invalid_profile'], 400);
        }
        foreach (['resources' => 3000, 'notes' => 5000] as $key => $limit) {
            if (isset($profile[$key]) && (!is_string($profile[$key]) || psyspace_text_length($profile[$key]) > $limit)) psyspace_json(['ok' => false, 'error' => 'invalid_profile'], 400);
        }
        $profileJson = json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($profileJson === false) psyspace_json(['ok' => false, 'error' => 'invalid_profile'], 400);
        if ($endDate === null || $requestDescription === null || $requestDescription === '') psyspace_json(['ok' => false, 'error' => 'missing_support_details'], 400);
    }
    foreach (['startDate', 'endDate'] as $key) {
        $value = $$key;
        if ($value !== null && $value !== '') {
            $date = DateTime::createFromFormat('!Y-m-d', (string)$value);
            if (!$date || $date->format('Y-m-d') !== $value) psyspace_json(['ok' => false, 'error' => 'invalid_date'], 400);
        } else {
            $$key = null;
        }
    }
    if ($profileProvided && ($startDate === null || $endDate === null || $requestType === '' || $requestDescription === null || $requestDescription === '')) psyspace_json(['ok' => false, 'error' => 'missing_support_details'], 400);
    if ($startDate !== null && $endDate !== null && $endDate < $startDate) psyspace_json(['ok' => false, 'error' => 'invalid_date_range'], 400);
    psyspace_require_student_access($pdo, $user, (int)$studentId);

    $pdo->beginTransaction();
    if ($supportId) {
        $extendedSet = $profileProvided || array_key_exists('request_description', $input) ? ', request_description = :request_description, psychological_profile = :psychological_profile' : '';
        $stmt = $pdo->prepare('UPDATE student_support SET status = :status, request_type = :request_type, start_date = :start_date, end_date = :end_date' . $extendedSet . ' WHERE id = :id AND student_id = :student_id');
        $params = [
            'status' => $status,
            'request_type' => $requestType !== '' ? $requestType : null,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'id' => (int)$supportId,
            'student_id' => (int)$studentId
        ];
        if ($extendedSet !== '') {
            $params['request_description'] = $requestDescription !== '' ? $requestDescription : null;
            $params['psychological_profile'] = $profileJson;
        }
        $stmt->execute($params);
        if ($stmt->rowCount() === 0) {
            $check = $pdo->prepare('SELECT 1 FROM student_support WHERE id = :id AND student_id = :student_id');
            $check->execute(['id' => (int)$supportId, 'student_id' => (int)$studentId]);
            if (!$check->fetchColumn()) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'not_found'], 404); }
        }
    } else {
        $stmt = $pdo->prepare('INSERT INTO student_support (student_id, status, request_type, request_description, psychological_profile, start_date, end_date, responsible_user_id) VALUES (:student_id, :status, :request_type, :request_description, :psychological_profile, :start_date, :end_date, :responsible_user_id)');
        $stmt->execute([
            'student_id' => (int)$studentId,
            'status' => $status,
            'request_type' => $requestType !== '' ? $requestType : null,
            'request_description' => $requestDescription !== '' ? $requestDescription : null,
            'psychological_profile' => $profileJson,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'responsible_user_id' => (int)$user['id']
        ]);
    }
    psyspace_audit($pdo, $user, 'support.manage', 'student', (int)$studentId);
    $pdo->commit();
    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Support API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
