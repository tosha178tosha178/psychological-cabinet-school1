<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/max-lib.php';

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (($user['role'] ?? '') !== 'class_teacher') {
        psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare('SELECT id,class_name,status,created_at,accepted_at FROM emergency_assistance_alerts WHERE id=:id AND teacher_id=:teacher_id LIMIT 1');
            $stmt->execute(['id'=>$id,'teacher_id'=>(int)$user['id']]);
        } else {
            $stmt = $pdo->prepare("SELECT id,class_name,status,created_at,accepted_at FROM emergency_assistance_alerts WHERE teacher_id=:teacher_id AND status IN ('pending','accepted') ORDER BY id DESC LIMIT 1");
            $stmt->execute(['teacher_id'=>(int)$user['id']]);
        }
        $alert = $stmt->fetch();
        psyspace_json(['ok'=>true,'alert'=>$alert ?: null]);
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);
    }
    psyspace_check_same_origin();
    psyspace_require_csrf_header();
    $payload = psyspace_read_json();
    $action = (string)($payload['action'] ?? '');

    if ($action === 'cancel') {
        $alertId = (int)($payload['alert_id'] ?? 0);
        if ($alertId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_alert_id'],400);

        // Only the initiating teacher may cancel, and only before a specialist accepts.
        $cancel = $pdo->prepare(
            "UPDATE emergency_assistance_alerts
             SET status='cancelled'
             WHERE id=:id AND teacher_id=:teacher_id AND status='pending'"
        );
        $cancel->execute(['id'=>$alertId,'teacher_id'=>(int)$user['id']]);
        if ($cancel->rowCount() !== 1) {
            $check = $pdo->prepare('SELECT status,class_name FROM emergency_assistance_alerts WHERE id=:id AND teacher_id=:teacher_id LIMIT 1');
            $check->execute(['id'=>$alertId,'teacher_id'=>(int)$user['id']]);
            $current = $check->fetch(PDO::FETCH_ASSOC);
            if (!$current) psyspace_json(['ok'=>false,'error'=>'alert_not_found'],404);
            if (($current['status'] ?? '') === 'accepted') psyspace_json(['ok'=>false,'error'=>'already_accepted','message'=>'Психологическая служба уже приняла сигнал. Отменить выезд через кабинет нельзя — свяжитесь со специалистом напрямую.'],409);
            if (($current['status'] ?? '') === 'cancelled') psyspace_json(['ok'=>true,'status'=>'cancelled','already_cancelled'=>true]);
            psyspace_json(['ok'=>false,'error'=>'cannot_cancel_alert'],409);
        }

        $classStmt = $pdo->prepare('SELECT class_name FROM emergency_assistance_alerts WHERE id=:id LIMIT 1');
        $classStmt->execute(['id'=>$alertId]);
        $className = (string)($classStmt->fetchColumn() ?: 'неизвестный класс');
        $recipientsStmt = $pdo->query(
            "SELECT m.max_user_id FROM users u
             INNER JOIN psyspace_max_links m ON m.user_id=u.id
             WHERE u.is_active=1 AND u.role IN ('admin','administrator','school_admin','psychologist')
               AND m.max_user_id IS NOT NULL"
        );
        $recipients = $recipientsStmt->fetchAll(PDO::FETCH_COLUMN);
        $message = "ℹ️ ЭКСТРЕННОЕ ОБРАЩЕНИЕ ОТМЕНЕНО\n\n"
            . "Класс: ".$className."\n"
            . "Заявка №".$alertId."\n"
            . "Классный руководитель отменил обращение. Сигнал был отправлен ошибочно либо необходимость в экстренном реагировании отпала. Не направляйте специалиста по этой заявке.";
        $notified = 0;
        foreach ($recipients as $maxUserId) {
            if (psyspace_max_send_user_message((int)$maxUserId,$message)) $notified++;
        }
        psyspace_audit($pdo,$user,'emergency_alert.cancel','emergency_assistance_alert',$alertId);
        psyspace_json(['ok'=>true,'status'=>'cancelled','notified'=>$notified]);
    }

    if ($action !== 'create') psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);

    // The class is resolved only from the teacher's own active user_class_access link.
    $classStmt = $pdo->prepare(
        'SELECT c.id,c.name FROM user_class_access a
         INNER JOIN classes c ON c.id=a.class_id AND c.is_active=1
         WHERE a.user_id=:user_id ORDER BY c.id LIMIT 2'
    );
    $classStmt->execute(['user_id'=>(int)$user['id']]);
    $classes = $classStmt->fetchAll();
    if (count($classes) !== 1) {
        psyspace_json(['ok'=>false,'error'=>count($classes) ? 'teacher_class_ambiguous' : 'teacher_class_not_assigned'],409);
    }
    $class = $classes[0];

    // Reuse an existing active alert instead of creating duplicates on repeated taps/reloads.
    $existingStmt = $pdo->prepare("SELECT id,class_name,status,created_at,accepted_at FROM emergency_assistance_alerts WHERE teacher_id=:teacher_id AND status IN ('pending','accepted') ORDER BY id DESC LIMIT 1");
    $existingStmt->execute(['teacher_id'=>(int)$user['id']]);
    $existing = $existingStmt->fetch();
    if ($existing) {
        // Never create a second active signal while the previous one is pending
        // or already accepted. This also makes retries safe after a page reload.
        psyspace_json(['ok'=>true,'alert'=>$existing,'reused'=>true]);
    }

    $recipientsStmt = $pdo->query(
        "SELECT u.id,m.max_user_id FROM users u
         INNER JOIN psyspace_max_links m ON m.user_id=u.id
         WHERE u.is_active=1 AND u.role IN ('admin','administrator','school_admin','psychologist')
         AND m.max_user_id IS NOT NULL"
    );
    $recipients = $recipientsStmt->fetchAll();
    $maxCfg = psyspace_max_config();
    if (empty($maxCfg['enabled']) || trim((string)($maxCfg['bot_token'] ?? '')) === '' || !$recipients) {
        psyspace_json(['ok'=>false,'error'=>'max_staff_not_connected'],503);
    }

    $plainToken = bin2hex(random_bytes(24));
    $tokenHash = hash('sha256',$plainToken);
    $insert = $pdo->prepare(
        "INSERT INTO emergency_assistance_alerts (teacher_id,class_id,class_name,status,accept_token_hash)
         VALUES (:teacher_id,:class_id,:class_name,'pending',:token_hash)"
    );
    $insert->execute([
        'teacher_id'=>(int)$user['id'],
        'class_id'=>(int)$class['id'],
        'class_name'=>(string)$class['name'],
        'token_hash'=>$tokenHash
    ]);
    $alertId = (int)$pdo->lastInsertId();

    $message = "🚨 ЭКСТРЕННАЯ ПОМОЩЬ — требуется реакция психологической службы\n\n"
        . "Класс: ".(string)$class['name']."\n"
        . "Инициатор: классный руководитель\n"
        . "Заявка №".$alertId."\n\n"
        . "Нажимайте «Принял информацию» только если сигнал принят и вы организуете немедленное прибытие специалиста к классу. После подтверждения классному руководителю будет показано, что психологическая служба уже в пути.";
    $sent = 0;
    foreach ($recipients as $recipient) {
        if (psyspace_max_send_emergency_alert((int)$recipient['max_user_id'],$message,'ea_accept:'.$alertId.':'.$plainToken)) $sent++;
    }
    if ($sent < 1) {
        $pdo->prepare("UPDATE emergency_assistance_alerts SET status='delivery_failed' WHERE id=:id AND status='pending'")->execute(['id'=>$alertId]);
        psyspace_json(['ok'=>false,'error'=>'max_delivery_failed'],502);
    }
    psyspace_audit($pdo,$user,'emergency_alert.create','emergency_assistance_alert',$alertId);
    $alert = ['id'=>$alertId,'class_name'=>(string)$class['name'],'status'=>'pending','created_at'=>date('Y-m-d H:i:s'),'accepted_at'=>null];
    psyspace_json(['ok'=>true,'alert'=>$alert,'notified'=>$sent],201);
} catch (Throwable $e) {
    error_log('[PsySpace emergency alert] '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
