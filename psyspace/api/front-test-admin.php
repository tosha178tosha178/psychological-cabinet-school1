<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/method-catalog.php';
require_once __DIR__ . '/method-definitions.php';

function front_admin_secret(): string {
    $path = __DIR__ . '/config.php';
    if (!is_file($path) || !is_readable($path)) throw new RuntimeException('Configuration unavailable');
    $config = require $path;
    $secret = is_array($config) ? (string)($config['setup_key'] ?? '') : '';
    if (strlen($secret) < 32 || str_contains($secret, 'ВПИШИТЕ_')) throw new RuntimeException('Secret unavailable');
    return $secret;
}
function front_admin_encrypt_pin(string $pin, string $secret): string {
    $nonce = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt($pin, 'aes-256-gcm', hash('sha256', $secret, true), OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false) throw new RuntimeException('Encryption failed');
    return base64_encode($nonce . $tag . $cipher);
}
function front_admin_decrypt_pin(string $encoded, string $secret): string {
    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) < 29) throw new RuntimeException('Invalid encrypted PIN');
    $pin = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', $secret, true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($pin === false) throw new RuntimeException('PIN decryption failed');
    return $pin;
}

try {
    $pdo = psyspace_db();
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET','POST','PATCH'], true)) { header('Allow: GET, POST, PATCH'); psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405); }
    if ($method !== 'GET') psyspace_check_same_origin();
    $user = psyspace_require_auth($pdo);
    // GET requests are read-only; release the PHP session lock so parallel search calls can run concurrently.
    if ($method === 'GET' && session_status() === PHP_SESSION_ACTIVE) session_write_close();
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');
    if ($method === 'GET') {
        if (!psyspace_user_has_permission($pdo, $user, 'diagnostics.view') && !psyspace_user_has_permission($pdo, $user, 'diagnostics.manage')) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
    } else {
        psyspace_require_csrf_header();
        psyspace_require_permission($pdo, $user, 'diagnostics.manage');
    }

    if ($method === 'GET') {
        $classId = filter_var($_GET['class_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$classId || $classId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_class'],400);
        psyspace_require_class_access($pdo, $user, (int)$classId);
        $sessionId = filter_var($_GET['session_id'] ?? null, FILTER_VALIDATE_INT);
        if ($sessionId) {
            $stmt = $pdo->prepare('SELECT id,class_id,title,status,connections_open,created_at,closed_at,expires_at,public_token FROM front_test_sessions WHERE id=:id AND class_id=:class_id');
            $stmt->execute(['id'=>(int)$sessionId,'class_id'=>(int)$classId]);
            $session = $stmt->fetch();
            if (!$session) psyspace_json(['ok'=>false,'error'=>'not_found'],404);
            $actionQuery = (string)($_GET['action'] ?? '');
            if ($actionQuery === 'connection_status') {
                $total = $pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id');
                $total->execute(['class_id'=>(int)$classId]);
                $connected = $pdo->prepare('SELECT COUNT(*) FROM front_test_connections WHERE front_session_id=:id AND last_seen_at>=DATE_SUB(NOW(),INTERVAL 45 SECOND)');
                $connected->execute(['id'=>(int)$sessionId]);
                psyspace_json(['ok'=>true,'connected'=>(int)$connected->fetchColumn(),'students_total'=>(int)$total->fetchColumn(),'connections_open'=>(bool)$session['connections_open']]);
            }
            if ($actionQuery === 'pin_status') {
                $total = $pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id');
                $total->execute(['class_id'=>(int)$classId]);
                $completed = $pdo->prepare('SELECT COUNT(*) FROM front_test_connections WHERE front_session_id=:id AND completed_at IS NOT NULL');
                $completed->execute(['id'=>(int)$sessionId]);
                psyspace_json(['ok'=>true,'completed'=>(int)$completed->fetchColumn(),'students_total'=>(int)$total->fetchColumn()]);
            }
            // Классный руководитель может просматривать карточку активного комплекса,
            // но не получает публичный токен и не может выполнять управляющие действия.
            if (($user['role'] ?? '') === 'class_teacher') $session['public_token'] = null;
            $methods = $pdo->prepare('SELECT fm.method_key,fm.method_session_id,fm.sort_order,COALESCE(ss.title,ms.title) AS title,COALESCE(ss.status,ms.status) AS method_status,COALESCE(ss.created_at,ms.created_at) AS created_at,COALESCE(ss.closed_at,ms.closed_at) AS closed_at,CASE WHEN fm.method_key=\'sociometry\' THEN (SELECT COUNT(*) FROM sociometry_responses sr WHERE sr.session_id=fm.method_session_id) ELSE (SELECT COUNT(*) FROM method_test_responses mr WHERE mr.session_id=fm.method_session_id) END AS response_count FROM front_test_methods fm LEFT JOIN sociometry_sessions ss ON fm.method_key=\'sociometry\' AND ss.id=fm.method_session_id LEFT JOIN method_test_sessions ms ON fm.method_key<>\'sociometry\' AND ms.id=fm.method_session_id WHERE fm.front_session_id=:id ORDER BY fm.sort_order');
            $methods->execute(['id'=>(int)$sessionId]);
            $total = $pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id');
            $total->execute(['class_id'=>(int)$classId]);
            $completed = $pdo->prepare('SELECT COUNT(*) FROM front_test_connections WHERE front_session_id=:id AND completed_at IS NOT NULL');
            $completed->execute(['id'=>(int)$sessionId]);
            psyspace_json(['ok'=>true,'session'=>$session,'methods'=>$methods->fetchAll(),'students_total'=>(int)$total->fetchColumn(),'completed_students'=>(int)$completed->fetchColumn()]);
        }
        $stmt = $pdo->prepare('SELECT f.id,f.title,f.status,f.created_at,f.closed_at,f.expires_at,COUNT(DISTINCT fm.id) AS methods_count,(SELECT COUNT(*) FROM front_test_connections fc WHERE fc.front_session_id=f.id AND fc.completed_at IS NOT NULL) AS completed_students,(SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=f.class_id) AS students_total FROM front_test_sessions f LEFT JOIN front_test_methods fm ON fm.front_session_id=f.id WHERE f.class_id=:class_id GROUP BY f.id ORDER BY f.id DESC');
        $stmt->execute(['class_id'=>(int)$classId]);
        $sessions = $stmt->fetchAll();
        // Для классного руководителя доступны и активные, и завершённые комплексы.
        psyspace_json(['ok'=>true,'sessions'=>$sessions]);
    }

    $input = psyspace_read_json();
    if ($method === 'POST') {
        $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
        $title = trim((string)($input['title'] ?? 'Фронтальное тестирование'));
        $source = (string)($input['source'] ?? 'custom');
        if (!$classId || $classId < 1 || $title === '' || psyspace_text_length($title) > 150) psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
        psyspace_require_class_access($pdo, $user, (int)$classId);
        if ($source === 'configured') {
            $stored = $pdo->query('SELECT methods_json FROM front_test_method_sets WHERE id=1 LIMIT 1')->fetchColumn();
            $requested = is_string($stored) ? json_decode($stored, true) : [];
        } elseif ($source === 'custom') {
            $requested = $input['methods'] ?? [];
        } else {
            psyspace_json(['ok'=>false,'error'=>'invalid_input'],400);
        }
        if (!is_array($requested) || !$requested) psyspace_json(['ok'=>false,'error'=>'empty_method_set'],400);
        $keys = array_values(array_unique(array_map('strval', $requested)));
        if (count($keys) !== count($requested)) psyspace_json(['ok'=>false,'error'=>'method_unavailable'],400);
        foreach ($keys as $key) {
            if ($key !== 'sociometry' && !psyspace_method_definition($pdo, $key)) psyspace_json(['ok'=>false,'error'=>'method_unavailable'],400);
            psyspace_require_method_catalog_visible($pdo, $key);
        }
        $rosterCount = $pdo->prepare('SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:id');
        $rosterCount->execute(['id'=>(int)$classId]);
        if ((int)$rosterCount->fetchColumn() < 2) psyspace_json(['ok'=>false,'error'=>'class_needs_two_students'],400);
        $pdo->beginTransaction();
        $token = bin2hex(random_bytes(32));
        $create = $pdo->prepare("INSERT INTO front_test_sessions (class_id,created_by,title,public_token,status,expires_at) VALUES (:class_id,:created_by,:title,:token,'open',DATE_ADD(NOW(),INTERVAL 10 YEAR))");
        $create->execute(['class_id'=>(int)$classId,'created_by'=>(int)$user['id'],'title'=>$title,'token'=>$token]);
        $frontId = (int)$pdo->lastInsertId();
        $link = $pdo->prepare("INSERT INTO front_test_methods (front_session_id,method_key,method_session_id,sort_order) VALUES (:front,:method,:child,:sort_order)");
        foreach ($keys as $index => $key) {
            if ($key === 'sociometry') {
                $childToken = bin2hex(random_bytes(32));
                $child = $pdo->prepare("INSERT INTO sociometry_sessions (class_id,created_by,title,public_token,status,connections_open,expires_at) VALUES (:class_id,:created_by,:title,:token,'open',0,DATE_ADD(NOW(),INTERVAL 30 DAY))");
                $child->execute(['class_id'=>(int)$classId,'created_by'=>(int)$user['id'],'title'=>'Социометрия · '.$title,'token'=>$childToken]);
            } else {
                $childToken = bin2hex(random_bytes(32));
                $child = $pdo->prepare("INSERT INTO method_test_sessions (class_id,created_by,method_key,title,public_token,status,expires_at,connections_open) VALUES (:class_id,:created_by,:method_key,:title,:token,'open',DATE_ADD(NOW(),INTERVAL 30 DAY),0)");
                $child->execute(['class_id'=>(int)$classId,'created_by'=>(int)$user['id'],'method_key'=>$key,'title'=>(string)(psyspace_method_definition($pdo, $key)['title'] ?? $key),'token'=>$childToken]);
            }
            $childId = (int)$pdo->lastInsertId();
            $link->execute(['front'=>$frontId,'method'=>$key,'child'=>$childId,'sort_order'=>$index+1]);
        }
        psyspace_audit($pdo,$user,'front_test.session.create','front_test_session',$frontId);
        $pdo->commit();
        psyspace_json(['ok'=>true,'session_id'=>$frontId,'token'=>$token,'url'=>'/psyspace/front-test.html?token='.$token],201);
    }

    $sessionId = filter_var($input['session_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$sessionId || $sessionId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_session'],400);
    $stmt = $pdo->prepare('SELECT id,class_id,status FROM front_test_sessions WHERE id=:id');
    $stmt->execute(['id'=>(int)$sessionId]);
    $session = $stmt->fetch();
    if (!$session) psyspace_json(['ok'=>false,'error'=>'not_found'],404);
    psyspace_require_class_access($pdo,$user,(int)$session['class_id']);
    $action = (string)($input['action'] ?? 'close');

    if ($action === 'close_connections') {
        if ($session['status'] !== 'open') psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
        $pdo->prepare('UPDATE front_test_sessions SET connections_open=0 WHERE id=:id')->execute(['id'=>(int)$sessionId]);
        psyspace_audit($pdo,$user,'front_test.session.close_connections','front_test_session',(int)$sessionId);
        psyspace_json(['ok'=>true,'connections_open'=>false]);
    }

    if ($action === 'get_pins') {
        if ($session['status'] !== 'open') psyspace_json(['ok'=>false,'error'=>'session_unavailable'],409);
        $secret = front_admin_secret();
        $roster = $pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:id ORDER BY s.display_name');
        $roster->execute(['id'=>(int)$session['class_id']]);
        $find = $pdo->prepare('SELECT pin_ciphertext,used_at FROM front_test_pins WHERE front_session_id=:sid AND student_id=:student');
        $insert = $pdo->prepare('INSERT INTO front_test_pins (front_session_id,student_id,pin_hash,pin_ciphertext) VALUES (:sid,:student,:hash,:cipher)');
        $recoveryFind = $pdo->prepare('SELECT recovery_pin_ciphertext FROM front_test_pins WHERE front_session_id=:sid AND student_id=:student');
        $recoverySave = $pdo->prepare('UPDATE front_test_pins SET recovery_pin_hash=:hash,recovery_pin_ciphertext=:cipher WHERE front_session_id=:sid AND student_id=:student');
        $pins = [];
        foreach ($roster->fetchAll() as $student) {
            $studentId = (int)$student['id'];
            $find->execute(['sid'=>(int)$sessionId,'student'=>$studentId]);
            $existing = $find->fetch();
            if ($existing) $pin = front_admin_decrypt_pin((string)$existing['pin_ciphertext'],$secret);
            else {
                $pin = (string)random_int(10000000,99999999);
                $hash = hash_hmac('sha256',(int)$sessionId.':'.$studentId.':'.$pin,$secret);
                $insert->execute(['sid'=>(int)$sessionId,'student'=>$studentId,'hash'=>$hash,'cipher'=>front_admin_encrypt_pin($pin,$secret)]);
            }
            $recoveryFind->execute(['sid'=>(int)$sessionId,'student'=>$studentId]);
            $recoveryRow = $recoveryFind->fetch();
            if ($recoveryRow && !empty($recoveryRow['recovery_pin_ciphertext'])) {
                $recoveryPin = front_admin_decrypt_pin((string)$recoveryRow['recovery_pin_ciphertext'],$secret);
            } else {
                $recoveryPin = (string)random_int(10000000,99999999);
                $recoveryHash = hash_hmac('sha256',(int)$sessionId.':'.$studentId.':'.$recoveryPin,$secret);
                $recoverySave->execute(['hash'=>$recoveryHash,'cipher'=>front_admin_encrypt_pin($recoveryPin,$secret),'sid'=>(int)$sessionId,'student'=>$studentId]);
            }
            $used = is_array($existing) && !empty($existing['used_at']);
            $pins[] = ['student_id'=>$studentId,'display_name'=>$student['display_name'],'pin'=>$pin,'recovery_pin'=>$recoveryPin,'used'=>$used];
        }
        psyspace_audit($pdo,$user,'front_test.session.pins.view','front_test_session',(int)$sessionId);
        psyspace_json(['ok'=>true,'pins'=>$pins]);
    }

    if ($action !== 'close') psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
    if ($session['status'] === 'closed') psyspace_json(['ok'=>true,'already_closed'=>true]);
    $pdo->beginTransaction();
    $pdo->prepare("UPDATE front_test_sessions SET status='closed',closed_at=COALESCE(closed_at,NOW()) WHERE id=:id")->execute(['id'=>(int)$sessionId]);
    $pdo->prepare("UPDATE sociometry_sessions ss INNER JOIN front_test_methods fm ON fm.method_session_id=ss.id SET ss.status='closed',ss.closed_at=COALESCE(ss.closed_at,NOW()),ss.connections_open=0 WHERE fm.front_session_id=:id")->execute(['id'=>(int)$sessionId]);
    $pdo->prepare("UPDATE method_test_sessions ms INNER JOIN front_test_methods fm ON fm.method_key<>'sociometry' AND fm.method_session_id=ms.id SET ms.status='closed',ms.closed_at=COALESCE(ms.closed_at,NOW()),ms.connections_open=0 WHERE fm.front_session_id=:id")->execute(['id'=>(int)$sessionId]);
    psyspace_audit($pdo,$user,'front_test.session.close','front_test_session',(int)$sessionId);
    $pdo->commit();
    psyspace_json(['ok'=>true]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Front test admin API failure: '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
