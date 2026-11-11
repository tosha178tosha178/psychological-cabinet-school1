<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/method-definitions.php';

function front_public_session(PDO $pdo, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $stmt = $pdo->prepare("SELECT f.id,f.class_id,f.title,f.status,f.connections_open,f.expires_at,c.name AS class_name FROM front_test_sessions f INNER JOIN classes c ON c.id=f.class_id AND c.is_active=1 WHERE f.public_token=:token LIMIT 1");
    $stmt->execute(['token' => $token]);
    $row = $stmt->fetch();
    if (!$row || $row['status'] !== 'open') return null;
    return $row;
}
function front_public_connection(PDO $pdo, int $sessionId, string $token, bool $lock = false): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $sql = 'SELECT id,student_id,pin_attempts,blocked_until,completed_at FROM front_test_connections WHERE front_session_id=:sid AND connection_token_hash=:hash LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['sid' => $sessionId, 'hash' => hash('sha256', $token)]);
    return $stmt->fetch() ?: null;
}
function front_public_secret(): string {
    $path = __DIR__ . '/config.php';
    if (!is_file($path) || !is_readable($path)) throw new RuntimeException('Configuration unavailable');
    $config = require $path;
    $secret = is_array($config) ? (string)($config['setup_key'] ?? '') : '';
    if (strlen($secret) < 32 || str_contains($secret, 'ВПИШИТЕ_')) throw new RuntimeException('Secret unavailable');
    return $secret;
}
function front_public_completed_methods(PDO $pdo, int $sessionId, int $studentId): array {
    $stmt = $pdo->prepare('SELECT method_key,method_session_id FROM front_test_methods WHERE front_session_id=:id ORDER BY sort_order');
    $stmt->execute(['id'=>$sessionId]);
    $completed = [];
    foreach ($stmt->fetchAll() as $method) {
        if ($method['method_key'] === 'sociometry') {
            $check = $pdo->prepare('SELECT 1 FROM sociometry_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');
        } else {
            $check = $pdo->prepare('SELECT 1 FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');
        }
        $check->execute(['sid'=>(int)$method['method_session_id'],'student'=>$studentId]);
        if ($check->fetchColumn()) $completed[] = (string)$method['method_key'];
    }
    return $completed;
}
function front_public_progress(PDO $pdo, int $sessionId, int $studentId): array {
    $stmt = $pdo->prepare('SELECT method_key,current_question_index,answers_json FROM front_test_progress WHERE front_session_id=:sid AND student_id=:student');
    $stmt->execute(['sid'=>$sessionId,'student'=>$studentId]);
    $progress = [];
    foreach ($stmt->fetchAll() as $row) {
        $answers = json_decode((string)$row['answers_json'], true);
        if (!is_array($answers)) $answers = [];
        $progress[(string)$row['method_key']] = ['current_question_index'=>(int)$row['current_question_index'],'answers'=>$answers];
    }
    return $progress;
}
function front_public_question_values(array $definition): array {
    $result = [];
    foreach (($definition['questions'] ?? []) as $question) {
        if (!is_array($question)) continue;
        $id = (string)($question['id'] ?? '');
        if ($id === '') continue;
        $options = $question['options'] ?? ($definition['scale'] ?? []);
        $allowed = [];
        foreach ($options as $key => $option) {
            $raw = is_array($option) ? ($option['value'] ?? $key) : $key;
            if (is_scalar($raw)) $allowed[] = (string)$raw;
        }
        $result[$id] = array_values(array_unique($allowed));
    }
    return $result;
}
function front_public_valid_method_answer(array $question, $value, array $allowed, bool $partial = false): bool {
    $type = (string)($question['type'] ?? 'single');
    if ($type === 'ranking') {
        if (!is_array($value) || count($value) !== count($allowed)) return false;
        $values = array_map('strval', $value);
        return count(array_unique($values)) === count($allowed) && !array_diff($allowed, $values) && !array_diff($values, $allowed);
    }
    if ($type === 'color') return is_string($value) && in_array($value, $allowed, true);
    if ($type === 'text') {
        if (!is_string($value)) return false;
        $value = trim($value);
        $max = min(5000, max(1, (int)($question['max_length'] ?? 1000)));
        return mb_strlen($value, 'UTF-8') <= $max && ($partial || empty($question['required']) || $value !== '');
    }
    if ($type === 'tree_positions') {
        if (!is_array($value)) return false;
        $current = trim((string)($value['current'] ?? ''));
        $desired = trim((string)($value['desired'] ?? ''));
        foreach ([$current, $desired] as $position) {
            if ($position !== '' && !preg_match('/^(?:[1-9]|1[0-9]|2[01])$/', $position)) return false;
        }
        if ($current !== '' && $desired !== '' && $current === $desired) return false;
        return $partial || (empty($question['required']) || ($current !== '' && $desired !== '' && $current !== $desired));
    }
    if ($type === 'answer_sheet') {
        if (!is_array($value) || !isset($value['cells']) || !is_array($value['cells']) || count($value['cells']) !== 25) return false;
        $totalPoints = 0;
        foreach (array_values($value['cells']) as $cell) {
            if (!is_array($cell)) return false;
            $strokes = $cell['strokes'] ?? [];
            if (!is_array($strokes) || count($strokes) > 200) return false;
            foreach ($strokes as $stroke) {
                if (!is_array($stroke) || !isset($stroke['points']) || !is_array($stroke['points']) || count($stroke['points']) < 1 || count($stroke['points']) > 1000) return false;
                foreach ($stroke['points'] as $point) {
                    if (!is_array($point) || count($point) !== 2 || !is_numeric($point[0]) || !is_numeric($point[1])) return false;
                    $x = (float)$point[0]; $y = (float)$point[1];
                    if (!is_finite($x) || !is_finite($y) || $x < 0 || $x > 1 || $y < 0 || $y > 1) return false;
                    if (++$totalPoints > 25000) return false;
                }
            }
        }
        return true;
    }
    if ($type === 'multiple') {
        if (!is_array($value) || (!$partial && !empty($question['required']) && count($value) < 1)) return false;
        $values = array_map('strval', $value);
        return count(array_unique($values)) === count($values) && !array_diff($values, $allowed);
    }
    return is_scalar($value) && in_array((string)$value, $allowed, true);
}

function front_public_answer_sheet_timing(int $timestamp): array {
    $zone = new DateTimeZone('Europe/Moscow');
    $date = (new DateTimeImmutable('@'.$timestamp))->setTimezone($zone);
    $weekday = (int)$date->format('w');
    $names = ['воскресенье','понедельник','вторник','среда','четверг','пятница','суббота'];
    return [
        'started_at'=>$date->format(DateTimeInterface::ATOM),
        'date'=>$date->format('Y-m-d'),
        'time'=>$date->format('H:i:s'),
        'weekday'=>$weekday,
        'weekday_name'=>$names[$weekday],
        'timezone'=>'Europe/Moscow'
    ];
}

function front_public_mark_if_complete(PDO $pdo, int $sessionId, int $studentId, int $connectionId): bool {
    $methods = $pdo->prepare('SELECT method_key,method_session_id FROM front_test_methods WHERE front_session_id=:id ORDER BY sort_order');
    $methods->execute(['id'=>$sessionId]);
    $all = $methods->fetchAll();
    if (!$all) return false;
    foreach ($all as $method) {
        if ($method['method_key'] === 'sociometry') {
            $check = $pdo->prepare('SELECT 1 FROM sociometry_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');
        } else {
            $check = $pdo->prepare('SELECT 1 FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');
        }
        $check->execute(['sid'=>(int)$method['method_session_id'],'student'=>$studentId]);
        if (!$check->fetchColumn()) return false;
    }
    $pdo->prepare('UPDATE front_test_pins SET used_at=COALESCE(used_at,NOW()) WHERE front_session_id=:sid AND student_id=:student')->execute(['sid'=>$sessionId,'student'=>$studentId]);
    $pdo->prepare('UPDATE front_test_connections SET completed_at=COALESCE(completed_at,NOW()),last_seen_at=NOW() WHERE id=:id')->execute(['id'=>$connectionId]);
    return true;
}

try {
    $pdo = psyspace_db();
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        $session = front_public_session($pdo, trim((string)($_GET['token'] ?? '')));
        if (!$session) psyspace_json(['ok' => false, 'error' => 'session_unavailable'], 404);
        $methods = $pdo->prepare("SELECT method_key,method_session_id,sort_order FROM front_test_methods WHERE front_session_id=:id ORDER BY sort_order");
        $methods->execute(['id' => (int)$session['id']]);
        $definitions = psyspace_method_definitions();
        $items = [];
        foreach ($methods->fetchAll() as $item) {
            $key = (string)$item['method_key'];
            $definition = $key === 'sociometry' ? null : ($definitions[$key] ?? null);
            if ($key !== 'sociometry' && !$definition) psyspace_json(['ok'=>false,'error'=>'method_unavailable'],409);
            if ($definition) {
                unset($definition['polarity']);
                // Баллы вариантов не передаются на ученический экран.
                if (isset($definition['questions']) && is_array($definition['questions'])) {
                    foreach ($definition['questions'] as $questionIndex => $question) {
                        if (!isset($question['options']) || !is_array($question['options'])) continue;
                        foreach ($definition['questions'][$questionIndex]['options'] as &$option) {
                            if (is_array($option)) unset($option['score']);
                        }
                        unset($option);
                    }
                }
            }
            $items[] = ['method_key'=>$key,'sort_order'=>(int)$item['sort_order'],'title'=>$key === 'sociometry' ? 'Социометрия' : $definition['title'],'definition'=>$definition];
        }
        psyspace_json(['ok' => true, 'title' => $session['title'], 'class_name' => $session['class_name'], 'methods' => $items]);
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
    psyspace_check_same_origin();
    $input = psyspace_read_json();
    $session = front_public_session($pdo, trim((string)($input['token'] ?? '')));
    if (!$session) psyspace_json(['ok' => false, 'error' => 'session_unavailable'], 404);
    $sessionId = (int)$session['id'];
    $action = (string)($input['action'] ?? '');
    $rawConnection = trim((string)($input['connection_token'] ?? ''));

    if ($action === 'connect') {
        if ($rawConnection !== '') {
            $known = front_public_connection($pdo, $sessionId, $rawConnection);
            if ($known) {
                // При повторном запуске страница просит подтвердить личность фамилией и секретным словом.
                // Связь с учеником на этом соединении сбрасывается, ответы и прогресс остаются в своих таблицах.
                if (!empty($known['completed_at'])) {
                    $pdo->prepare('UPDATE front_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id' => (int)$known['id']]);
                    psyspace_json(['ok'=>true,'connection_token'=>$rawConnection,'identified'=>false,'completed'=>true,'connections_open'=>(bool)$session['connections_open']]);
                }
                $pdo->prepare('UPDATE front_test_connections SET student_id=NULL,last_seen_at=NOW(),pin_attempts=0,blocked_until=NULL WHERE id=:id')
                    ->execute(['id' => (int)$known['id']]);
                psyspace_json(['ok'=>true,'connection_token'=>$rawConnection,'identified'=>false,'completed'=>false,'connections_open'=>(bool)$session['connections_open']]);
            }
        }
        // Новое устройство может открыть форму входа даже после закрытия общего подключения.
        // Для уже зарегистрированного ученика API потребует фамилию и секретное слово.
        $rawConnection = bin2hex(random_bytes(32));
        $stmt = $pdo->prepare('INSERT INTO front_test_connections (front_session_id,connection_token_hash) VALUES (:id,:hash)');
        $stmt->execute(['id' => $sessionId, 'hash' => hash('sha256', $rawConnection)]);
        psyspace_json(['ok' => true, 'connection_token' => $rawConnection, 'identified' => false, 'connections_open' => (bool)$session['connections_open']], 201);
    }

    if ($action === 'heartbeat') {
        $connection = front_public_connection($pdo, $sessionId, $rawConnection);
        if (!$connection) psyspace_json(['ok' => false, 'error' => 'connection_expired'], 410);
        $pdo->prepare('UPDATE front_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id' => (int)$connection['id']]);
        psyspace_json(['ok' => true]);
    }

    if ($action === 'pin') {
        $pin = (string)($input['pin'] ?? '');
        if (!preg_match('/^[0-9]{8}$/', $pin)) psyspace_json(['ok' => false, 'error' => 'invalid_pin'], 400);
        $pdo->beginTransaction();
        $connection = front_public_connection($pdo, $sessionId, $rawConnection, true);
        if (!$connection) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'connection_expired'], 410); }
        if (!empty($connection['blocked_until']) && strtotime((string)$connection['blocked_until']) > time()) {
            $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'pin_temporarily_blocked'], 429);
        }
        if (!empty($connection['student_id'])) {
            $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'already_identified'], 409);
        }
        $secret = front_public_secret();

        // Дополнительное ограничение на уровне IP и комплекса: создание новых
        // подключений не позволяет обнулить общий счётчик подбора PIN.
        // Сохраняем только HMAC IP, сам адрес в базе не записывается.
        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (!filter_var($clientIp, FILTER_VALIDATE_IP)) $clientIp = 'unknown';
        $ipHash = hash_hmac('sha256', $sessionId . ':' . $clientIp, $secret);
        $pdo->prepare('INSERT IGNORE INTO front_test_pin_limits (front_session_id,ip_hash,attempts,window_started_at) VALUES (:sid,:hash,0,NOW())')
            ->execute(['sid' => $sessionId, 'hash' => $ipHash]);
        $ipLimitStmt = $pdo->prepare('SELECT attempts,window_started_at,blocked_until FROM front_test_pin_limits WHERE front_session_id=:sid AND ip_hash=:hash FOR UPDATE');
        $ipLimitStmt->execute(['sid' => $sessionId, 'hash' => $ipHash]);
        $ipLimit = $ipLimitStmt->fetch();
        if (!$ipLimit) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
        }
        $windowStarted = strtotime((string)$ipLimit['window_started_at']);
        if (!$windowStarted || $windowStarted <= time() - 600) {
            $pdo->prepare('UPDATE front_test_pin_limits SET attempts=0,window_started_at=NOW(),blocked_until=NULL WHERE front_session_id=:sid AND ip_hash=:hash')
                ->execute(['sid' => $sessionId, 'hash' => $ipHash]);
            $ipLimit['attempts'] = 0;
            $ipLimit['blocked_until'] = null;
        }
        if (!empty($ipLimit['blocked_until']) && strtotime((string)$ipLimit['blocked_until']) > time()) {
            $pdo->rollBack();
            psyspace_json(['ok' => false, 'error' => 'pin_temporarily_blocked'], 429);
        }

        $stmt = $pdo->prepare('SELECT p.student_id,p.pin_hash,p.recovery_pin_hash FROM front_test_pins p INNER JOIN students s ON s.id=p.student_id INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE p.front_session_id=:sid AND s.is_active=1 AND h.class_id=:class_id');
        $stmt->execute(['sid' => $sessionId, 'class_id' => (int)$session['class_id']]);
        $studentId = 0;
        $isRecoveryPin = false;
        foreach ($stmt->fetchAll() as $row) {
            $expected = hash_hmac('sha256', $sessionId . ':' . (int)$row['student_id'] . ':' . $pin, $secret);
            if (hash_equals((string)$row['pin_hash'], $expected)) { $studentId = (int)$row['student_id']; break; }
            if (!empty($row['recovery_pin_hash']) && hash_equals((string)$row['recovery_pin_hash'], $expected)) { $studentId = (int)$row['student_id']; $isRecoveryPin = true; break; }
        }
        if (!$studentId) {
            $attempts = (int)$connection['pin_attempts'] + 1;
            $connectionBlocked = $attempts >= 8 ? date('Y-m-d H:i:s', time() + 300) : null;
            $ipAttempts = (int)$ipLimit['attempts'] + 1;
            // До 100 ошибочных вводов с одного IP за 10 минут; затем пауза 10 минут.
            $ipBlocked = $ipAttempts >= 100 ? date('Y-m-d H:i:s', time() + 600) : null;
            $pdo->prepare('UPDATE front_test_connections SET pin_attempts=:n,blocked_until=:b WHERE id=:id')
                ->execute(['n' => $attempts, 'b' => $connectionBlocked, 'id' => (int)$connection['id']]);
            $pdo->prepare('UPDATE front_test_pin_limits SET attempts=:attempts,blocked_until=:blocked WHERE front_session_id=:sid AND ip_hash=:hash')
                ->execute(['attempts' => $ipAttempts, 'blocked' => $ipBlocked, 'sid' => $sessionId, 'hash' => $ipHash]);
            $pdo->commit();
            $isBlocked = $connectionBlocked !== null || $ipBlocked !== null;
            psyspace_json(['ok' => false, 'error' => $isBlocked ? 'pin_temporarily_blocked' : 'invalid_pin'], $isBlocked ? 429 : 400);
        }
        $pinRow = $pdo->prepare('SELECT used_at,surname_key,secret_word_hash FROM front_test_pins WHERE front_session_id=:sid AND student_id=:student FOR UPDATE');
        $pinRow->execute(['sid' => $sessionId, 'student' => $studentId]);
        $pinData = $pinRow->fetch();
        if (!$pinData || $pinData['used_at']) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'already_submitted'], 409); }
        if (!$isRecoveryPin && !empty($pinData['surname_key']) && !empty($pinData['secret_word_hash'])) { $pdo->rollBack(); psyspace_json(['ok'=>false,'error'=>'identity_required'],409); }
        // Новый вход по PIN переносит активное подключение на текущее устройство, не затрагивая черновик.
        $pdo->prepare('DELETE FROM front_test_connections WHERE front_session_id=:sid AND student_id=:student AND id<>:id')->execute(['sid'=>$sessionId,'student'=>$studentId,'id'=>(int)$connection['id']]);
        $pdo->prepare('UPDATE front_test_connections SET student_id=:student,pin_attempts=0,blocked_until=NULL,last_seen_at=NOW() WHERE id=:id')->execute(['student' => $studentId, 'id' => (int)$connection['id']]);
        $pdo->commit();
        $roster = $pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id ORDER BY s.display_name');
        $roster->execute(['class_id' => (int)$session['class_id']]);
        $identityStmt = $pdo->prepare('SELECT surname_key,secret_word_hash FROM front_test_pins WHERE front_session_id=:sid AND student_id=:student LIMIT 1');
        $identityStmt->execute(['sid'=>$sessionId,'student'=>$studentId]);
        $identity = $identityStmt->fetch() ?: [];
        psyspace_json(['ok' => true, 'student_id' => $studentId, 'needs_identity' => !$isRecoveryPin && (empty($identity['surname_key']) || empty($identity['secret_word_hash'])), 'students' => $roster->fetchAll(), 'completed_methods' => front_public_completed_methods($pdo,$sessionId,$studentId), 'progress' => front_public_progress($pdo,$sessionId,$studentId)]);
    }

    if ($action === 'register_identity') {
        $surname = trim((string)($input['surname'] ?? ''));
        $secretWord = trim((string)($input['secret_word'] ?? ''));
        $surname = preg_replace('/\\s+/u', ' ', $surname) ?? '';
        if ($surname === '' || mb_strlen($surname, 'UTF-8') < 2 || mb_strlen($surname, 'UTF-8') > 100 || $secretWord === '' || mb_strlen($secretWord, 'UTF-8') < 3 || mb_strlen($secretWord, 'UTF-8') > 100 || strlen($secretWord) > 72) {
            psyspace_json(['ok'=>false,'error'=>'invalid_identity'],400);
        }
        $first = mb_substr($surname,0,1,'UTF-8');
        $surname = mb_strtoupper($first,'UTF-8').mb_substr($surname,1,null,'UTF-8');
        $surnameKey = mb_strtolower($surname,'UTF-8');
        $secretWord = mb_strtolower($secretWord,'UTF-8');
        $pdo->beginTransaction();
        $connection = front_public_connection($pdo,$sessionId,$rawConnection,true);
        if (!$connection || empty($connection['student_id'])) psyspace_json(['ok'=>false,'error'=>'pin_required'],403);
        $studentId = (int)$connection['student_id'];
        $pinRow = $pdo->prepare('SELECT surname_key,secret_word_hash FROM front_test_pins WHERE front_session_id=:sid AND student_id=:student FOR UPDATE');
        $pinRow->execute(['sid'=>$sessionId,'student'=>$studentId]);
        $identity = $pinRow->fetch();
        if (!$identity) psyspace_json(['ok'=>false,'error'=>'identity_unavailable'],404);
        if (!empty($identity['surname_key']) || !empty($identity['secret_word_hash'])) psyspace_json(['ok'=>false,'error'=>'identity_already_set'],409);
        $sameSurname = $pdo->prepare('SELECT secret_word_hash FROM front_test_pins WHERE front_session_id=:sid AND surname_key=:surname AND student_id<>:student');
        $sameSurname->execute(['sid'=>$sessionId,'surname'=>$surnameKey,'student'=>$studentId]);
        foreach ($sameSurname->fetchAll(PDO::FETCH_COLUMN) as $existingHash) {
            if ($existingHash && password_verify($secretWord,(string)$existingHash)) psyspace_json(['ok'=>false,'error'=>'identity_conflict'],409);
        }
        $pdo->prepare('UPDATE front_test_pins SET surname_key=:surname,secret_word_hash=:secret WHERE front_session_id=:sid AND student_id=:student')
            ->execute(['surname'=>$surnameKey,'secret'=>password_hash($secretWord,PASSWORD_DEFAULT),'sid'=>$sessionId,'student'=>$studentId]);
        $pdo->commit();
        $roster = $pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id ORDER BY s.display_name');
        $roster->execute(['class_id'=>(int)$session['class_id']]);
        psyspace_json(['ok'=>true,'student_id'=>$studentId,'students'=>$roster->fetchAll(),'completed_methods'=>front_public_completed_methods($pdo,$sessionId,$studentId),'progress'=>front_public_progress($pdo,$sessionId,$studentId)]);
    }

    if ($action === 'resume_identity') {
        $surname = trim((string)($input['surname'] ?? ''));
        $secretWord = trim((string)($input['secret_word'] ?? ''));
        $surname = preg_replace('/\\s+/u', ' ', $surname) ?? '';
        if ($surname === '' || mb_strlen($surname,'UTF-8') < 2 || mb_strlen($surname,'UTF-8') > 100 || $secretWord === '' || mb_strlen($secretWord,'UTF-8') > 100 || strlen($secretWord) > 72) {
            psyspace_json(['ok'=>false,'error'=>'invalid_identity'],400);
        }
        $surname = mb_strtoupper(mb_substr($surname,0,1,'UTF-8'),'UTF-8').mb_substr($surname,1,null,'UTF-8');
        $surnameKey = mb_strtolower($surname,'UTF-8');
        $secretWord = mb_strtolower($secretWord,'UTF-8');
        $pdo->beginTransaction();
        $connection = front_public_connection($pdo,$sessionId,$rawConnection,true);
        if (!$connection) psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);
        if (!empty($connection['student_id'])) psyspace_json(['ok'=>false,'error'=>'already_identified'],409);

        $secret = front_public_secret();
        $clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if (!filter_var($clientIp,FILTER_VALIDATE_IP)) $clientIp = 'unknown';
        $ipHash = hash_hmac('sha256',$sessionId.':'.$clientIp,$secret);
        $pdo->prepare('INSERT IGNORE INTO front_test_pin_limits (front_session_id,ip_hash,attempts,window_started_at) VALUES (:sid,:hash,0,NOW())')
            ->execute(['sid'=>$sessionId,'hash'=>$ipHash]);
        $limitStmt = $pdo->prepare('SELECT attempts,window_started_at,blocked_until FROM front_test_pin_limits WHERE front_session_id=:sid AND ip_hash=:hash FOR UPDATE');
        $limitStmt->execute(['sid'=>$sessionId,'hash'=>$ipHash]);
        $limit = $limitStmt->fetch();
        if (!$limit) psyspace_json(['ok'=>false,'error'=>'server_error'],500);
        $windowStarted = strtotime((string)$limit['window_started_at']);
        if (!$windowStarted || $windowStarted <= time()-600) {
            $pdo->prepare('UPDATE front_test_pin_limits SET attempts=0,window_started_at=NOW(),blocked_until=NULL WHERE front_session_id=:sid AND ip_hash=:hash')
                ->execute(['sid'=>$sessionId,'hash'=>$ipHash]);
            $limit['attempts']=0; $limit['blocked_until']=null;
        }
        if (!empty($limit['blocked_until']) && strtotime((string)$limit['blocked_until'])>time()) psyspace_json(['ok'=>false,'error'=>'identity_temporarily_blocked'],429);

        $find = $pdo->prepare('SELECT p.student_id,p.secret_word_hash FROM front_test_pins p INNER JOIN students s ON s.id=p.student_id AND s.is_active=1 INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL AND h.class_id=:class_id WHERE p.front_session_id=:sid AND p.surname_key=:surname');
        $find->execute(['class_id'=>(int)$session['class_id'],'sid'=>$sessionId,'surname'=>$surnameKey]);
        $studentId = 0;
        foreach ($find->fetchAll() as $candidate) {
            if (!empty($candidate['secret_word_hash']) && password_verify($secretWord,(string)$candidate['secret_word_hash'])) {
                $studentId = (int)$candidate['student_id'];
                break;
            }
        }
        if (!$studentId) {
            $attempts=(int)$limit['attempts']+1;
            $blocked=$attempts>=20?date('Y-m-d H:i:s',time()+600):null;
            $pdo->prepare('UPDATE front_test_pin_limits SET attempts=:attempts,blocked_until=:blocked WHERE front_session_id=:sid AND ip_hash=:hash')
                ->execute(['attempts'=>$attempts,'blocked'=>$blocked,'sid'=>$sessionId,'hash'=>$ipHash]);
            $pdo->commit();
            psyspace_json(['ok'=>false,'error'=>$blocked?'identity_temporarily_blocked':'identity_not_found'],$blocked?429:400);
        }
        $pdo->prepare('UPDATE front_test_pin_limits SET attempts=0,window_started_at=NOW(),blocked_until=NULL WHERE front_session_id=:sid AND ip_hash=:hash')
            ->execute(['sid'=>$sessionId,'hash'=>$ipHash]);
        $pdo->prepare('DELETE FROM front_test_connections WHERE front_session_id=:sid AND student_id=:student AND id<>:id')
            ->execute(['sid'=>$sessionId,'student'=>$studentId,'id'=>(int)$connection['id']]);
        $pinStatus = $pdo->prepare('SELECT used_at FROM front_test_pins WHERE front_session_id=:sid AND student_id=:student');
        $pinStatus->execute(['sid'=>$sessionId,'student'=>$studentId]);
        $isCompleted = (bool)$pinStatus->fetchColumn();
        $pdo->prepare('UPDATE front_test_connections SET student_id=:student,completed_at=IF(:completed=1,COALESCE(completed_at,NOW()),NULL),last_seen_at=NOW() WHERE id=:id')
            ->execute(['student'=>$studentId,'completed'=>$isCompleted?1:0,'id'=>(int)$connection['id']]);
        $pdo->commit();
        $roster = $pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id ORDER BY s.display_name');
        $roster->execute(['class_id'=>(int)$session['class_id']]);
        psyspace_json(['ok'=>true,'student_id'=>$studentId,'completed'=>$isCompleted,'students'=>$roster->fetchAll(),'completed_methods'=>front_public_completed_methods($pdo,$sessionId,$studentId),'progress'=>front_public_progress($pdo,$sessionId,$studentId)]);
    }

    if ($action === 'start_raven_timer' || $action === 'start_answer_sheet') {
        $methodKey = trim((string)($input['method_key'] ?? ''));
        $isRaven = $action === 'start_raven_timer';
        if ($isRaven !== str_starts_with($methodKey, 'raven_spm_') || (!$isRaven && $methodKey !== 'intellectual_lability')) {
            psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
        }
        $connection = front_public_connection($pdo,$sessionId,$rawConnection);
        if (!$connection || empty($connection['student_id'])) psyspace_json(['ok'=>false,'error'=>'pin_required'],403);
        $studentId = (int)$connection['student_id'];
        $child = $pdo->prepare("SELECT fm.method_session_id FROM front_test_methods fm INNER JOIN method_test_sessions ms ON ms.id=fm.method_session_id AND ms.method_key=fm.method_key AND ms.class_id=:class_id AND ms.status='open' WHERE fm.front_session_id=:front_id AND fm.method_key=:method_key LIMIT 1");
        $child->execute(['class_id'=>(int)$session['class_id'],'front_id'=>$sessionId,'method_key'=>$methodKey]);
        $childId = (int)$child->fetchColumn();
        if (!$childId) psyspace_json(['ok'=>false,'error'=>'method_unavailable'],409);
        $done = $pdo->prepare('SELECT id FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');
        $done->execute(['sid'=>$childId,'student'=>$studentId]);
        if ($done->fetchColumn()) psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);
        $pdo->prepare("INSERT INTO method_test_progress(session_id,student_id,current_question_index,answers_json,started_at) VALUES(:sid,:student,0,'{}',NOW()) ON DUPLICATE KEY UPDATE started_at=COALESCE(started_at,NOW())")
            ->execute(['sid'=>$childId,'student'=>$studentId]);
        $started = $pdo->prepare('SELECT UNIX_TIMESTAMP(started_at) FROM method_test_progress WHERE session_id=:sid AND student_id=:student LIMIT 1');
        $started->execute(['sid'=>$childId,'student'=>$studentId]);
        $startedAt = (int)$started->fetchColumn();
        $pdo->prepare('UPDATE front_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
        if ($isRaven) {
            $deadline = $startedAt + 240;
            psyspace_json(['ok'=>true,'started_at'=>$startedAt,'deadline'=>$deadline,'remaining'=>max(0,$deadline-time())]);
        }
        psyspace_json(['ok'=>true,'timing'=>front_public_answer_sheet_timing($startedAt),'started_at'=>$startedAt]);
    }

    if ($action === 'submit_timeout') {
        $methodKey = trim((string)($input['method_key'] ?? ''));
        if (!str_starts_with($methodKey,'raven_spm_')) psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
        $definitions = psyspace_method_definitions();
        $definition = $definitions[$methodKey] ?? null;
        if (!$definition) psyspace_json(['ok'=>false,'error'=>'method_unavailable'],409);
        $connection = front_public_connection($pdo,$sessionId,$rawConnection,true);
        if (!$connection || empty($connection['student_id'])) psyspace_json(['ok'=>false,'error'=>'pin_required'],403);
        $studentId = (int)$connection['student_id'];
        $child = $pdo->prepare("SELECT fm.method_session_id FROM front_test_methods fm INNER JOIN method_test_sessions ms ON ms.id=fm.method_session_id AND ms.method_key=fm.method_key AND ms.class_id=:class_id AND ms.status='open' WHERE fm.front_session_id=:front_id AND fm.method_key=:method_key LIMIT 1");
        $child->execute(['class_id'=>(int)$session['class_id'],'front_id'=>$sessionId,'method_key'=>$methodKey]);
        $childId = (int)$child->fetchColumn();
        if (!$childId) psyspace_json(['ok'=>false,'error'=>'method_unavailable'],409);
        $started = $pdo->prepare('SELECT UNIX_TIMESTAMP(started_at) FROM method_test_progress WHERE session_id=:sid AND student_id=:student LIMIT 1');
        $started->execute(['sid'=>$childId,'student'=>$studentId]);
        $startedAt = (int)$started->fetchColumn();
        if (!$startedAt) psyspace_json(['ok'=>false,'error'=>'timer_not_started'],409);
        $remaining = $startedAt + 240 - time();
        if ($remaining > 0) psyspace_json(['ok'=>false,'error'=>'timer_not_expired','remaining'=>$remaining],409);
        $progress = front_public_progress($pdo,$sessionId,$studentId);
        $saved = is_array($progress[$methodKey]['answers'] ?? null) ? $progress[$methodKey]['answers'] : [];
        $posted = $input['answers'] ?? [];
        if (!is_array($posted)) $posted = [];
        $answers = array_replace($saved,$posted);
        $questionValues = front_public_question_values($definition);
        $clean = []; $sum = 0.0;
        foreach ($definition['questions'] as $question) {
            $qid = (string)$question['id'];
            if (!array_key_exists($qid,$answers)) continue;
            $value = $answers[$qid];
            if (!front_public_valid_method_answer($question,$value,$questionValues[$qid] ?? [],true)) psyspace_json(['ok'=>false,'error'=>'invalid_answers_value'],400);
            $clean[$qid] = $value;
            foreach (($question['options'] ?? []) as $option) {
                if (is_array($option) && (string)($option['value'] ?? '') === (string)$value && isset($option['score']) && is_numeric($option['score'])) {
                    $sum += (float)$option['score']; break;
                }
            }
        }
        $pdo->beginTransaction();
        $lock = $pdo->prepare("SELECT id FROM front_test_sessions WHERE id=:id AND status='open' AND expires_at>NOW() FOR UPDATE");
        $lock->execute(['id'=>$sessionId]);
        if (!$lock->fetchColumn()) { $pdo->rollBack(); psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404); }
        $existing = $pdo->prepare('SELECT id FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');
        $existing->execute(['sid'=>$childId,'student'=>$studentId]);
        if ($existing->fetchColumn()) { $pdo->rollBack(); psyspace_json(['ok'=>false,'error'=>'already_submitted'],409); }
        $score = count($definition['questions']) ? round($sum/count($definition['questions']),3) : 0;
        $insert = $pdo->prepare('INSERT INTO method_test_responses(session_id,student_id,answers_json,score) VALUES(:sid,:student,:answers,:score)');
        $insert->execute(['sid'=>$childId,'student'=>$studentId,'answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'score'=>$score]);
        $pdo->prepare('DELETE FROM front_test_progress WHERE front_session_id=:sid AND student_id=:student AND method_key=:key')->execute(['sid'=>$sessionId,'student'=>$studentId,'key'=>$methodKey]);
        $completed = front_public_mark_if_complete($pdo,$sessionId,$studentId,(int)$connection['id']);
        $pdo->commit();
        psyspace_json(['ok'=>true,'completed'=>$completed,'completed_methods'=>front_public_completed_methods($pdo,$sessionId,$studentId),'timed_out'=>true]);
    }

    if ($action === 'save_progress') {
        $methodKey = trim((string)($input['method_key'] ?? ''));
        $step = filter_var($input['current_question_index'] ?? null, FILTER_VALIDATE_INT);
        $answers = $input['answers'] ?? null;
        if (!is_array($answers) || $step === false || $step < 0) psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
        $connection = front_public_connection($pdo,$sessionId,$rawConnection);
        if (!$connection || empty($connection['student_id'])) psyspace_json(['ok'=>false,'error'=>'pin_required'],403);
        $studentId = (int)$connection['student_id'];
        $methodStmt = $pdo->prepare('SELECT method_session_id FROM front_test_methods WHERE front_session_id=:sid AND method_key=:key LIMIT 1');
        $methodStmt->execute(['sid'=>$sessionId,'key'=>$methodKey]);
        if (!(int)$methodStmt->fetchColumn()) psyspace_json(['ok'=>false,'error'=>'method_unavailable'],409);
        $definitions = psyspace_method_definitions();
        if ($methodKey === 'sociometry') $questionIds = ['seat_positive','seat_negative','birthday_positive','birthday_negative'];
        else {
            $definition = $definitions[$methodKey] ?? null;
            if (!$definition) psyspace_json(['ok'=>false,'error'=>'method_unavailable'],409);
            $questionValues = front_public_question_values($definition);
            $questionIds = array_keys($questionValues);
            $questionsById = [];
            foreach ($definition['questions'] as $question) $questionsById[(string)$question['id']] = $question;
        }
        if ($step >= count($questionIds)) psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
        $clean = [];
        if ($methodKey === 'sociometry') {
            $allowedIds = [];
            $roster = $pdo->prepare('SELECT s.id FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:cid');
            $roster->execute(['cid'=>(int)$session['class_id']]);
            foreach ($roster->fetchAll(PDO::FETCH_COLUMN) as $id) $allowedIds[(int)$id] = true;
            foreach ($questionIds as $questionId) {
                if (!array_key_exists($questionId,$answers)) continue;
                $ids = $answers[$questionId];
                if (!is_array($ids) || count($ids)>3) psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
                $ids = array_map('intval',$ids);
                if (count(array_unique($ids))!==count($ids)) psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
                foreach ($ids as $id) if ($id<1 || $id===$studentId || !isset($allowedIds[$id])) psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
                $clean[$questionId] = $ids;
            }
            $none = $answers['_none'] ?? [];
            if (!is_array($none)) psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
            $clean['_none'] = [];
            foreach ($questionIds as $questionId) {
                if (isset($none[$questionId]) && !is_bool($none[$questionId])) psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
                $clean['_none'][$questionId] = !empty($none[$questionId]);
                if ($clean['_none'][$questionId] && !empty($clean[$questionId])) psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
            }
        } else {
            $allowedKeys = array_fill_keys($questionIds,true);
            foreach ($answers as $questionId=>$value) {
                $questionId = (string)$questionId;
                if (!isset($allowedKeys[$questionId]) || !front_public_valid_method_answer($questionsById[$questionId],$value,$questionValues[$questionId]??[],true)) psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
                $clean[$questionId] = $value;
            }
        }
        $pdo->prepare('INSERT INTO front_test_progress(front_session_id,student_id,method_key,current_question_index,answers_json) VALUES(:sid,:student,:key,:step,:answers) ON DUPLICATE KEY UPDATE current_question_index=VALUES(current_question_index),answers_json=VALUES(answers_json),updated_at=CURRENT_TIMESTAMP')
            ->execute(['sid'=>$sessionId,'student'=>$studentId,'key'=>$methodKey,'step'=>$step,'answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $pdo->prepare('UPDATE front_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
        psyspace_json(['ok'=>true,'saved'=>true]);
    }

    if ($action === 'submit_sociometry') {
        $answers = $input['answers'] ?? null;
        $questions = ['seat_positive','seat_negative','birthday_positive','birthday_negative'];
        if (!is_array($answers)) psyspace_json(['ok' => false, 'error' => 'answers_required'], 400);
        $none = $answers['_none'] ?? [];
        if (!is_array($none)) psyspace_json(['ok'=>false,'error'=>'invalid_choices'],400);
        foreach ($questions as $question) {
            $ids = $answers[$question] ?? null;
            $isNone = !empty($none[$question]);
            if (!is_array($ids) || count($ids) > 3 || (count($ids) < 1 && !$isNone) || ($isNone && count($ids) > 0)) psyspace_json(['ok' => false, 'error' => 'select_one_to_three'], 400);
            $ids = array_map('intval', $ids);
            if (count(array_unique($ids)) !== count($ids) || ($ids && min($ids) < 1)) psyspace_json(['ok' => false, 'error' => 'invalid_choices'], 400);
            $answers[$question] = $ids;
        }
        $pdo->beginTransaction();
        $connection = front_public_connection($pdo, $sessionId, $rawConnection, true);
        if (!$connection || empty($connection['student_id'])) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'pin_required'], 403); }
        $studentId = (int)$connection['student_id'];
        $methodStmt = $pdo->prepare("SELECT method_session_id FROM front_test_methods WHERE front_session_id=:id AND method_key='sociometry' LIMIT 1");
        $methodStmt->execute(['id' => $sessionId]);
        $sociometrySessionId = (int)$methodStmt->fetchColumn();
        if (!$sociometrySessionId) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'method_unavailable'], 409); }
        $lock = $pdo->prepare("SELECT id FROM front_test_sessions WHERE id=:id AND status='open' AND expires_at>NOW() FOR UPDATE");
        $lock->execute(['id' => $sessionId]);
        if (!$lock->fetchColumn()) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'session_unavailable'], 404); }
        $allIds = [];
        foreach ($questions as $question) {
            if (in_array($studentId, $answers[$question], true)) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'invalid_choices'], 400); }
            $allIds = array_merge($allIds, $answers[$question]);
        }
        $allIds = array_values(array_unique($allIds));
        if ($allIds) {
            $marks = implode(',', array_fill(0, count($allIds), '?'));
            $check = $pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=? AND s.id IN (' . $marks . ')');
            $check->execute(array_merge([(int)$session['class_id']], $allIds));
            if ((int)$check->fetchColumn() !== count($allIds)) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'choice_not_in_class'], 400); }
        }
        $existing = $pdo->prepare('SELECT id FROM sociometry_responses WHERE session_id=:sid AND student_id=:student');
        $existing->execute(['sid' => $sociometrySessionId, 'student' => $studentId]);
        if ($existing->fetchColumn()) { $pdo->rollBack(); psyspace_json(['ok' => false, 'error' => 'already_submitted'], 409); }
        $response = $pdo->prepare('INSERT INTO sociometry_responses (session_id,student_id) VALUES (:sid,:student)');
        $response->execute(['sid' => $sociometrySessionId, 'student' => $studentId]);
        $responseId = (int)$pdo->lastInsertId();
        $insert = $pdo->prepare('INSERT INTO sociometry_choices (response_id,question_code,chosen_student_id) VALUES (:response,:question,:chosen)');
        foreach ($questions as $question) foreach ($answers[$question] as $chosenId) $insert->execute(['response' => $responseId, 'question' => $question, 'chosen' => $chosenId]);
        $pdo->prepare('DELETE FROM front_test_progress WHERE front_session_id=:sid AND student_id=:student AND method_key=\'sociometry\'')->execute(['sid'=>$sessionId,'student'=>$studentId]);
        $completed = front_public_mark_if_complete($pdo,$sessionId,$studentId,(int)$connection['id']);
        $pdo->commit();
        psyspace_json(['ok' => true, 'completed' => $completed, 'completed_methods' => front_public_completed_methods($pdo,$sessionId,$studentId)]);
    }

    if ($action === 'submit_method') {
        $methodKey = trim((string)($input['method_key'] ?? ''));
        $definitions = psyspace_method_definitions();
        $definition = $definitions[$methodKey] ?? null;
        if (!$definition) psyspace_json(['ok'=>false,'error'=>'method_unavailable'],409);
        $answers = $input['answers'] ?? null;
        if (!is_array($answers)) psyspace_json(['ok'=>false,'error'=>'invalid_answers'],400);
        $clean = [];
        $sum = 0.0;
        $questionValues = front_public_question_values($definition);
        foreach ($definition['questions'] as $question) {
            $questionId = (string)$question['id'];
            if (!array_key_exists($questionId,$answers)) {
                if (!array_key_exists('required',$question) || (bool)$question['required']) psyspace_json(['ok'=>false,'error'=>'invalid_answers'],400);
                continue;
            }
            $value = $answers[$questionId];
            if (!front_public_valid_method_answer($question,$value,$questionValues[$questionId]??[])) psyspace_json(['ok'=>false,'error'=>'invalid_answers'],400);
            $clean[$questionId] = $value;
            // Качественные и составные ответы не переводим в искусственные числовые баллы.
            $questionType = (string)($question['type'] ?? 'single');
            if (in_array($questionType, ['ranking','color','text','tree_positions','answer_sheet','multiple'], true)) continue;
            $scoreValue = (float)$value;
            foreach (($question['options'] ?? []) as $option) {
                if (is_array($option) && (string)($option['value'] ?? '') === (string)$value && isset($option['score']) && is_numeric($option['score'])) {
                    $scoreValue = (float)$option['score'];
                    break;
                }
            }
            $sum += $scoreValue;
        }
        $pdo->beginTransaction();
        $connection = front_public_connection($pdo,$sessionId,$rawConnection,true);
        if (!$connection || empty($connection['student_id'])) { $pdo->rollBack(); psyspace_json(['ok'=>false,'error'=>'pin_required'],403); }
        $studentId = (int)$connection['student_id'];
        $lock = $pdo->prepare("SELECT id FROM front_test_sessions WHERE id=:id AND status='open' AND expires_at>NOW() FOR UPDATE");
        $lock->execute(['id'=>$sessionId]);
        if (!$lock->fetchColumn()) { $pdo->rollBack(); psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404); }
        $child = $pdo->prepare("SELECT fm.method_session_id FROM front_test_methods fm INNER JOIN method_test_sessions ms ON ms.id=fm.method_session_id AND ms.method_key=fm.method_key AND ms.class_id=:class_id AND ms.status='open' WHERE fm.front_session_id=:front_id AND fm.method_key=:method_key LIMIT 1");
        $child->execute(['class_id'=>(int)$session['class_id'],'front_id'=>$sessionId,'method_key'=>$methodKey]);
        $childId = (int)$child->fetchColumn();
        if (!$childId) { $pdo->rollBack(); psyspace_json(['ok'=>false,'error'=>'method_unavailable'],409); }
        if ($methodKey === 'intellectual_lability') {
            foreach ($definition['questions'] as $question) {
                $qid = (string)$question['id'];
                if (isset($clean[$qid]) && is_array($clean[$qid])) {
                    $started = $pdo->prepare('SELECT UNIX_TIMESTAMP(started_at) FROM method_test_progress WHERE session_id=:sid AND student_id=:student LIMIT 1');
                    $started->execute(['sid'=>$childId,'student'=>$studentId]);
                    $startedAt = (int)$started->fetchColumn();
                    if ($startedAt) $clean[$qid]['meta'] = front_public_answer_sheet_timing($startedAt);
                }
            }
        }
        $existing = $pdo->prepare('SELECT id FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');
        $existing->execute(['sid'=>$childId,'student'=>$studentId]);
        if ($existing->fetchColumn()) { $pdo->rollBack(); psyspace_json(['ok'=>false,'error'=>'already_submitted'],409); }
        $numericQuestionCount = count(array_filter($definition['questions'],static fn($question)=>!in_array((string)($question['type'] ?? 'single'),['ranking','color','text','tree_positions','answer_sheet','multiple'],true)));
        $score = $numericQuestionCount > 0 ? round($sum / $numericQuestionCount,3) : 0;
        $insert = $pdo->prepare('INSERT INTO method_test_responses(session_id,student_id,answers_json,score) VALUES(:sid,:student,:answers,:score)');
        $insert->execute(['sid'=>$childId,'student'=>$studentId,'answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'score'=>$score]);
        $pdo->prepare('DELETE FROM front_test_progress WHERE front_session_id=:sid AND student_id=:student AND method_key=:key')->execute(['sid'=>$sessionId,'student'=>$studentId,'key'=>$methodKey]);
        $completed = front_public_mark_if_complete($pdo,$sessionId,$studentId,(int)$connection['id']);
        $pdo->commit();
        psyspace_json(['ok'=>true,'completed'=>$completed,'completed_methods'=>front_public_completed_methods($pdo,$sessionId,$studentId)]);
    }

    psyspace_json(['ok' => false, 'error' => 'invalid_action'], 400);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Front public API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
