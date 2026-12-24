<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
psyspace_require_method('GET');
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    // Read-only search request: release the session lock before running queries.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'support.view');

    $classId = isset($_GET['class_id']) ? filter_var($_GET['class_id'], FILTER_VALIDATE_INT) : null;
    $studentId = isset($_GET['student_id']) ? filter_var($_GET['student_id'], FILTER_VALIDATE_INT) : null;
    if (isset($_GET['student_id']) && (!$studentId || $studentId < 1)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
    }
    if (isset($_GET['class_id']) && (!$classId || $classId < 1)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
    }
    if ($classId !== null) psyspace_require_class_access($pdo, $user, (int)$classId);

    // Optional folder scope for the mockup: retain one active record per pupil in each category.
    // The unfiltered endpoint keeps its original one-pupil-per-row behavior.
    $supportKind = $_GET['support_kind'] ?? null;
    $kindCondition = '';
    if ($supportKind !== null) {
        if (!in_array($supportKind, ['ovz', 'individual'], true)) {
            psyspace_json(['ok' => false, 'error' => 'invalid_support_kind'], 400);
        }
        // Class teachers must not be able to infer restricted support categories.
        if (($user['role'] ?? '') === 'class_teacher') {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $operator = $supportKind === 'ovz' ? '=' : '<>';
        $kindCondition = " AND BINARY LEFT(COALESCE(ss2.request_type, ''), 4) {$operator} BINARY 'ОВЗ:'";
    }

    $search = trim((string)($_GET['q'] ?? ''));
    if (psyspace_text_length($search) > 100) {
        psyspace_json(['ok' => false, 'error' => 'search_too_long'], 400);
    }

    $select = 'SELECT s.id, s.display_name, s.gender, h.class_id, c.name AS class_name';
    if (($user['role'] ?? '') !== 'class_teacher') {
        $select .= ', ss.id AS support_id, ss.status, ss.request_type, ss.start_date, ss.end_date';
    }
    $sql = $select . " FROM student_support ss
            INNER JOIN students s ON s.id = ss.student_id AND s.is_active = 1
            INNER JOIN student_class_history h ON h.student_id = s.id AND h.end_date IS NULL
            INNER JOIN classes c ON c.id = h.class_id AND c.is_active = 1
            WHERE ss.status IN ('new', 'in_progress')
              AND ss.id = (
                SELECT MAX(ss2.id) FROM student_support ss2
                WHERE ss2.student_id = s.id AND ss2.status IN ('new', 'in_progress'){$kindCondition}
              )";
    $params = [];
    if ($studentId !== null) {
        $sql .= ' AND s.id = :student_id';
        $params['student_id'] = (int)$studentId;
    }
    if (!psyspace_is_admin($user)) {
        $sql .= ' AND EXISTS (
            SELECT 1 FROM user_class_access a
            WHERE a.user_id = :user_id AND a.class_id = h.class_id
        )';
        $params['user_id'] = (int)$user['id'];
    }
    if ($classId !== null) {
        $sql .= ' AND h.class_id = :class_id';
        $params['class_id'] = (int)$classId;
    }
    if ($search !== '') {
        $like = '%' . $search . '%';
        if (($user['role'] ?? '') === 'class_teacher') {
            $sql .= ' AND s.display_name LIKE :search_name';
            $params['search_name'] = $like;
        } else {
            $sql .= ' AND (s.display_name LIKE :search_name OR c.name LIKE :search_class OR ss.request_type LIKE :search_type)';
            $params['search_name'] = $like;
            $params['search_class'] = $like;
            $params['search_type'] = $like;
        }
    }
    $sql .= ' ORDER BY c.name, s.display_name, ss.id DESC LIMIT 300';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    psyspace_audit($pdo, $user, 'support.list', 'class', $classId !== null ? (int)$classId : null);
    psyspace_json(['ok' => true, 'students' => $items]);
} catch (Throwable $e) {
    error_log('[PsySpace] Support list failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
