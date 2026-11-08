<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/diagnostics-delete-functions.php';

function psyspace_demo_pin_secret(): string
{
    $configPath = __DIR__ . '/config.php';
    if (!is_file($configPath) || !is_readable($configPath)) {
        throw new RuntimeException('PsySpace configuration is unavailable.');
    }
    $config = require $configPath;
    $secret = is_array($config) ? (string)($config['setup_key'] ?? '') : '';
    if (strlen($secret) < 32 || str_contains($secret, 'ВПИШИТЕ_')) {
        throw new RuntimeException('PIN encryption key is unavailable.');
    }
    return $secret;
}

function psyspace_demo_encrypt_pin(string $pin, string $secret): string
{
    $key = hash('sha256', $secret, true);
    $nonce = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($pin, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) {
        throw new RuntimeException('PIN encryption failed.');
    }
    return base64_encode($nonce . $tag . $cipher);
}

function psyspace_demo_academic_year(): string
{
    $year = (int)date('Y');
    if ((int)date('n') < 8) {
        $year--;
    }
    return $year . '-' . ($year + 1);
}

function psyspace_demo_class(PDO $pdo, bool $lock = false): ?array
{
    $sql = 'SELECT id, name, academic_year, is_active FROM classes
            WHERE name = :name AND academic_year = :year
            ORDER BY id DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['name' => '1 А — демонстрация', 'year' => psyspace_demo_academic_year()]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (!psyspace_is_admin($user)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $class = psyspace_demo_class($pdo);
        if (!$class) {
            psyspace_json(['ok' => true, 'exists' => false]);
        }
        $stmt = $pdo->prepare(
            "SELECT d.id, d.title, d.status,
                    (SELECT COUNT(*) FROM students s
                     INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL
                     WHERE h.class_id=d.class_id AND s.is_active=1 AND s.notes LIKE 'PSYSPACE_DEMO:%') AS demo_students,
                    (SELECT COUNT(*) FROM sociometry_responses r WHERE r.session_id=d.id) AS response_count
             FROM sociometry_sessions d
             WHERE d.class_id=:class_id AND d.title='Демонстрация — 1 А (тестовые данные)'
             ORDER BY d.id DESC LIMIT 1"
        );
        $stmt->execute(['class_id' => (int)$class['id']]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);
        psyspace_json([
            'ok' => true,
            'exists' => (bool)$session,
            'class_name' => (string)$class['name'],
            'session' => $session ?: null,
        ]);
    }

    if ($method !== 'POST') {
        header('Allow: GET, POST');
        psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }

    psyspace_check_same_origin();
    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $action = (string)($input['action'] ?? 'create');

    if ($action === 'create') {
        $pdo->beginTransaction();
        if (psyspace_demo_class($pdo, true)) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'demo_already_exists'], 409);
        }

        $year = psyspace_demo_academic_year();
        $classInsert = $pdo->prepare(
            'INSERT INTO classes (name, academic_year, is_active) VALUES (:name, :year, 1)'
        );
        $classInsert->execute(['name' => '1 А — демонстрация', 'year' => $year]);
        $classId = (int)$pdo->lastInsertId();

        $marker = bin2hex(random_bytes(16));
        $studentInsert = $pdo->prepare(
            'INSERT INTO students (display_name, birth_date, gender, is_active, notes)
             VALUES (:name, NULL, :gender, 1, :notes)'
        );
        $historyInsert = $pdo->prepare(
            'INSERT INTO student_class_history (student_id, class_id, start_date, end_date)
             VALUES (:student_id, :class_id, CURRENT_DATE(), NULL)'
        );
        $studentIds = [];
        for ($i = 1; $i <= 23; $i++) {
            $studentInsert->execute([
                'name' => sprintf('Демо ученик %02d', $i),
                'gender' => $i <= 12 ? 'М' : 'Ж',
                'notes' => 'PSYSPACE_DEMO:' . $marker,
            ]);
            $studentId = (int)$pdo->lastInsertId();
            $studentIds[] = $studentId;
            $historyInsert->execute(['student_id' => $studentId, 'class_id' => $classId]);
        }

        $token = bin2hex(random_bytes(32));
        $sessionInsert = $pdo->prepare(
            "INSERT INTO sociometry_sessions
             (class_id, created_by, title, public_token, status, expires_at, connections_open)
             VALUES (:class_id, :created_by, 'Демонстрация — 1 А (тестовые данные)', :token, 'open',
                     DATE_ADD(NOW(), INTERVAL 30 DAY), 1)"
        );
        $sessionInsert->execute([
            'class_id' => $classId,
            'created_by' => (int)$user['id'],
            'token' => $token,
        ]);
        $sessionId = (int)$pdo->lastInsertId();

        $secret = psyspace_demo_pin_secret();
        $pinInsert = $pdo->prepare(
            'INSERT INTO sociometry_pins (session_id, student_id, pin_hash, pin_ciphertext, used_at)
             VALUES (:session_id, :student_id, :pin_hash, :pin_ciphertext, :used_at)'
        );
        $pins = [];
        foreach ($studentIds as $index => $studentId) {
            $pin = (string)random_int(10000000, 99999999);
            $hash = hash_hmac('sha256', $sessionId . ':' . $studentId . ':' . $pin, $secret);
            $usedAt = $index < 21 ? date('Y-m-d H:i:s') : null;
            $pinInsert->execute([
                'session_id' => $sessionId,
                'student_id' => $studentId,
                'pin_hash' => $hash,
                'pin_ciphertext' => psyspace_demo_encrypt_pin($pin, $secret),
                'used_at' => $usedAt,
            ]);
            $pins[$studentId] = $pin;
        }

        $responseInsert = $pdo->prepare(
            'INSERT INTO sociometry_responses (session_id, student_id) VALUES (:session_id, :student_id)'
        );
        $choiceInsert = $pdo->prepare(
            'INSERT INTO sociometry_choices (response_id, question_code, chosen_student_id)
             VALUES (:response_id, :question_code, :chosen_student_id)'
        );
        $questions = ['seat_positive', 'seat_negative', 'birthday_positive', 'birthday_negative'];
        for ($i = 0; $i < 21; $i++) {
            $studentId = $studentIds[$i];
            $responseInsert->execute(['session_id' => $sessionId, 'student_id' => $studentId]);
            $responseId = (int)$pdo->lastInsertId();
            foreach ($questions as $question) {
                $candidates = array_values(array_filter(
                    $studentIds,
                    static fn(int $candidate): bool => $candidate !== $studentId
                ));
                shuffle($candidates);
                $choiceCount = random_int(1, 3);
                for ($j = 0; $j < $choiceCount; $j++) {
                    $choiceInsert->execute([
                        'response_id' => $responseId,
                        'question_code' => $question,
                        'chosen_student_id' => $candidates[$j],
                    ]);
                }
            }
        }

        psyspace_audit($pdo, $user, 'sociometry.demo.create', 'sociometry_session', $sessionId);
        $pdo->commit();
        psyspace_json([
            'ok' => true,
            'class_id' => $classId,
            'session_id' => $sessionId,
            'students_total' => 23,
            'responses_created' => 21,
            'students_without_responses' => 2,
            'status' => 'open',
        ], 201);
    }

    if ($action === 'delete') {
        psyspace_require_destructive_admin($pdo, $user, (string)($input['admin_password'] ?? ''));
        $pdo->beginTransaction();
        $class = psyspace_demo_class($pdo, true);
        if (!$class) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'demo_not_found'], 404);
        }
        $classId = (int)$class['id'];

        $roster = $pdo->prepare(
            "SELECT DISTINCT s.id, s.notes
             FROM students s
             INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL
             WHERE h.class_id=:class_id AND s.is_active=1
             ORDER BY s.id"
        );
        $roster->execute(['class_id' => $classId]);
        $students = $roster->fetchAll(PDO::FETCH_ASSOC);
        if (count($students) !== 23) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'demo_roster_mismatch'], 409);
        }
        foreach ($students as $student) {
            if (!str_starts_with((string)($student['notes'] ?? ''), 'PSYSPACE_DEMO:')) {
                $pdo->rollBack();
                psyspace_json(['ok' => false, 'error' => 'demo_marker_mismatch'], 409);
            }
        }

        $sessionStmt = $pdo->prepare(
            "SELECT id FROM sociometry_sessions
             WHERE class_id=:class_id AND title='Демонстрация — 1 А (тестовые данные)'
             ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $sessionStmt->execute(['class_id' => $classId]);
        $sessionId = (int)($sessionStmt->fetchColumn() ?: 0);
        if ($sessionId < 1) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'demo_session_not_found'], 409);
        }

        $pdo->prepare('DELETE FROM sociometry_progress WHERE session_id=:session_id')
            ->execute(['session_id' => $sessionId]);
        $deleted = psyspace_delete_sociometry_sessions($pdo, [$sessionId]);

        $studentIds = array_map(static fn(array $row): int => (int)$row['id'], $students);
        $holders = implode(',', array_fill(0, count($studentIds), '?'));
        $historyDelete = $pdo->prepare(
            'DELETE FROM student_class_history WHERE student_id IN (' . $holders . ')'
        );
        $historyDelete->execute($studentIds);
        $studentDelete = $pdo->prepare(
            "DELETE FROM students WHERE id IN (" . $holders . ") AND notes LIKE 'PSYSPACE_DEMO:%'"
        );
        $studentDelete->execute($studentIds);

        $remaining = $pdo->prepare(
            'SELECT COUNT(*) FROM student_class_history WHERE class_id=:class_id'
        );
        $remaining->execute(['class_id' => $classId]);
        if ((int)$remaining->fetchColumn() !== 0) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'demo_class_has_history'], 409);
        }
        $pdo->prepare('DELETE FROM classes WHERE id=:id')->execute(['id' => $classId]);
        psyspace_audit($pdo, $user, 'sociometry.demo.delete', 'class', $classId);
        $pdo->commit();
        psyspace_json(['ok' => true, 'deleted' => $deleted, 'students' => count($studentIds)]);
    }

    psyspace_json(['ok' => false, 'error' => 'invalid_action'], 400);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[PsySpace] Sociometry demo administration failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
