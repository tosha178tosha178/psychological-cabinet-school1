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
        psyspace_require_permission($pdo, $user, 'students.view');
        psyspace_require_permission($pdo, $user, 'contacts.view');
        $studentId = filter_var($_GET['student_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$studentId || $studentId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
        psyspace_require_student_access($pdo, $user, (int)$studentId);
        $stmt = $pdo->prepare('SELECT id, contact_type, contact_value, created_at FROM student_contacts WHERE student_id = :id ORDER BY id');
        $stmt->execute(['id' => (int)$studentId]);
        psyspace_audit($pdo, $user, 'contacts.view', 'student', (int)$studentId);
        psyspace_json(['ok' => true, 'contacts' => $stmt->fetchAll()]);
    }

    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'contacts.manage');
    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$studentId || $studentId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
    psyspace_require_student_access($pdo, $user, (int)$studentId);
    $pdo->beginTransaction();
    if (($input['action'] ?? 'add') === 'delete') {
        $contactId = filter_var($input['contact_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$contactId || $contactId < 1) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'invalid_contact'], 400); }
        $stmt = $pdo->prepare('DELETE FROM student_contacts WHERE id = :contact_id AND student_id = :student_id');
        $stmt->execute(['contact_id' => (int)$contactId, 'student_id' => (int)$studentId]);
    } else {
        $type = $input['contact_type'] ?? '';
        $value = trim((string)($input['contact_value'] ?? ''));
        if (!in_array($type, ['home_phone', 'parent_phone', 'other'], true) || $value === '' || psyspace_text_length($value) > 100) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'invalid_contact'], 400);
        }
        $stmt = $pdo->prepare('INSERT INTO student_contacts (student_id, contact_type, contact_value) VALUES (:student_id, :type, :value)');
        $stmt->execute(['student_id' => (int)$studentId, 'type' => $type, 'value' => $value]);
    }
    psyspace_audit($pdo, $user, 'contacts.manage', 'student', (int)$studentId);
    $pdo->commit();
    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Contacts API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
