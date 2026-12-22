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
        psyspace_require_permission($pdo, $user, 'students.archive');
        $classId = isset($_GET['class_id']) ? filter_var($_GET['class_id'], FILTER_VALIDATE_INT) : null;
        if (isset($_GET['class_id']) && (!$classId || $classId < 1)) {
            psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        }
        if ($classId !== null) psyspace_require_class_access($pdo, $user, (int)$classId);
        $search = trim((string)($_GET['q'] ?? ''));
        if (psyspace_text_length($search) > 100) {
            psyspace_json(['ok' => false, 'error' => 'search_too_long'], 400);
        }
        $sql = 'SELECT s.id, s.display_name, s.birth_date, s.gender,
                       h.class_id, c.name AS class_name, h.end_date AS archived_on
                FROM students s
                INNER JOIN student_class_history h ON h.student_id = s.id
                INNER JOIN classes c ON c.id = h.class_id
                WHERE s.is_active = 0
                  AND h.id = (
                    SELECT MAX(h2.id) FROM student_class_history h2
                    WHERE h2.student_id = s.id
                  )';
        $params = [];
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
            $sql .= ' AND (s.display_name LIKE :search OR c.name LIKE :search_class)';
            $like = '%' . $search . '%';
            $params['search'] = $like;
            $params['search_class'] = $like;
        }
        $order = ' ORDER BY h.end_date DESC, s.display_name LIMIT 300';
        try {
            $stmt = $pdo->prepare($sql . ' AND NOT EXISTS (
                SELECT 1 FROM student_archive_cleared ac WHERE ac.history_id = h.id
            )' . $order);
            $stmt->execute($params);
        } catch (PDOException $missingArchiveTable) {
            // До первой очистки таблица исключений может ещё не существовать.
            if ((string)($missingArchiveTable->errorInfo[0] ?? $missingArchiveTable->getCode()) !== '42S02') {
                throw $missingArchiveTable;
            }
            $stmt = $pdo->prepare($sql . $order);
            $stmt->execute($params);
        }
        $students = $stmt->fetchAll();
        psyspace_audit($pdo, $user, 'students.archive.list', 'class', $classId !== null ? (int)$classId : null);
        psyspace_json(['ok' => true, 'students' => $students]);
    }

    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    if (($input['action'] ?? '') === 'clear') {
        // Отдельное право администратора; право students.archive недостаточно.
        if (!psyspace_is_admin($user)) psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$classId || $classId < 1 || ($input['confirm'] ?? false) !== true) {
            psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
        }
        psyspace_require_class_access($pdo, $user, (int)$classId);
        // Архив — представление истории неактивных учащихся. Исключения
        // хранятся на сервере, не уничтожая карточки и связанные результаты.
        // Инициализируем таблицу до транзакции (DDL делает implicit commit).
        $pdo->exec('CREATE TABLE IF NOT EXISTS student_archive_cleared (
            history_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            cleared_by BIGINT UNSIGNED NOT NULL,
            cleared_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT id FROM classes WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => (int)$classId]);
        if (!$lock->fetchColumn()) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'invalid_class'], 404);
        }
        $clear = $pdo->prepare('INSERT INTO student_archive_cleared (history_id, cleared_by)
            SELECT h.id, :user_id
            FROM students s
            INNER JOIN student_class_history h ON h.student_id = s.id
            WHERE s.is_active = 0 AND h.class_id = :class_id
              AND h.id = (SELECT MAX(h2.id) FROM student_class_history h2 WHERE h2.student_id = s.id)
              AND NOT EXISTS (SELECT 1 FROM student_archive_cleared ac WHERE ac.history_id = h.id)');
        $clear->execute(['user_id' => (int)$user['id'], 'class_id' => (int)$classId]);
        $clearedCount = $clear->rowCount();
        psyspace_audit($pdo, $user, 'students.archive.clear', 'class', (int)$classId);
        $pdo->commit();
        psyspace_json(['ok' => true, 'cleared_count' => $clearedCount]);
    }
    $studentId = filter_var($input['student_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$studentId || $studentId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_student'], 400);
    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'students.archive');
    psyspace_require_student_access($pdo, $user, (int)$studentId);
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('UPDATE students SET is_active = 0 WHERE id = :id AND is_active = 1');
    $stmt->execute(['id' => (int)$studentId]);
    if ($stmt->rowCount() > 0) {
        $history = $pdo->prepare('UPDATE student_class_history SET end_date = CURRENT_DATE() WHERE student_id = :id AND end_date IS NULL');
        $history->execute(['id' => (int)$studentId]);
        psyspace_audit($pdo, $user, 'student.archive', 'student', (int)$studentId);
    }
    $pdo->commit();
    psyspace_json(['ok' => true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Student archive failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
