<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/max-lib.php';

function psyspace_emergency_alert_is_staff(array $user): bool {
    return in_array((string)($user['role'] ?? ''), ['admin','administrator','school_admin','psychologist'], true);
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $role = (string)($user['role'] ?? '');
    $isTeacher = in_array($role, ['class_teacher','teacher'], true);
    $isStaff = psyspace_emergency_alert_is_staff($user);
    if (!$isTeacher && !$isStaff) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);

    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        if ($isStaff) {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $stmt = $pdo->query(
                "SELECT a.id,a.class_name,a.status,a.created_at,a.accepted_at,
                        UNIX_TIMESTAMP(a.created_at) AS created_at_ts,UNIX_TIMESTAMP(a.accepted_at) AS accepted_at_ts,UNIX_TIMESTAMP(NOW()) AS server_now_ts,
                        t.full_name AS teacher_name,p.full_name AS accepted_by_name
                 FROM emergency_assistance_alerts a
                 LEFT JOIN users t ON t.id=a.teacher_id
                 LEFT JOIN users p ON p.id=a.accepted_by
                 WHERE a.status='pending'
                    OR (a.status='accepted' AND a.accepted_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE))
                 ORDER BY a.created_at ASC,a.id ASC LIMIT 30"
            );
            psyspace_json(['ok'=>true,'alerts'=>$stmt->fetchAll(PDO::FETCH_ASSOC)]);
        }
        $id = (int)($_GET['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare('SELECT id,class_name,status,created_at,accepted_at,UNIX_TIMESTAMP(created_at) AS created_at_ts,UNIX_TIMESTAMP(NOW()) AS server_now_ts FROM emergency_assistance_alerts WHERE id=:id AND teacher_id=:teacher_id LIMIT 1');
            $stmt->execute(['id'=>$id,'teacher_id'=>(int)$user['id']]);
        } else {
            $stmt = $pdo->prepare("SELECT id,class_name,status,created_at,accepted_at,UNIX_TIMESTAMP(created_at) AS created_at_ts,UNIX_TIMESTAMP(NOW()) AS server_now_ts FROM emergency_assistance_alerts WHERE teacher_id=:teacher_id AND status IN ('pending','accepted') ORDER BY id DESC LIMIT 1");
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

    if ($action === 'accept_cabinet') {
        if (!$isStaff) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
        $alertId = (int)($payload['alert_id'] ?? 0);
        if ($alertId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_alert_id'],400);

        // A single atomic state transition decides who accepted the alert,
        // including races with another browser or the MAX callback.
        $accept = $pdo->prepare(
            "UPDATE emergency_assistance_alerts
             SET status='accepted',accepted_by=:accepted_by,accepted_at=NOW()
             WHERE id=:id AND status='pending'"
        );
        $accept->execute(['accepted_by'=>(int)$user['id'],'id'=>$alertId]);
        $acceptedNow = $accept->rowCount() === 1;

        $info = $pdo->prepare(
            "SELECT a.status,a.class_name,a.accepted_at,UNIX_TIMESTAMP(a.created_at) AS created_at_ts,UNIX_TIMESTAMP(a.accepted_at) AS accepted_at_ts,UNIX_TIMESTAMP(NOW()) AS server_now_ts,
                    t.full_name AS teacher_name,tmax.max_user_id AS teacher_max_id,
                    p.id AS accepted_by_id,p.full_name AS accepted_by_name
             FROM emergency_assistance_alerts a
             INNER JOIN users t ON t.id=a.teacher_id
             LEFT JOIN psyspace_max_links tmax ON tmax.user_id=t.id
             LEFT JOIN users p ON p.id=a.accepted_by
             WHERE a.id=:id LIMIT 1"
        );
        $info->execute(['id'=>$alertId]);
        $alert = $info->fetch(PDO::FETCH_ASSOC);
        if (!$alert) psyspace_json(['ok'=>false,'error'=>'alert_not_found'],404);
        if ($alert['status'] !== 'accepted') psyspace_json(['ok'=>false,'error'=>'alert_not_pending'],409);

        if ($acceptedNow) {
            $acceptedByName = trim((string)($alert['accepted_by_name'] ?? ''));
            if ($acceptedByName === '') $acceptedByName = 'Психологическая служба';
            // Notify every MAX-linked psychologist/admin, including the person who accepted in the cabinet.
            $recipientsStmt = $pdo->query(
                "SELECT DISTINCT m.max_user_id
                 FROM psyspace_max_links m
                 INNER JOIN users u ON u.id=m.user_id
                 WHERE u.is_active=1
                   AND u.role IN ('admin','administrator','school_admin','psychologist')
                   AND m.max_user_id IS NOT NULL"
            );
            $teamMessage = "✅ ИНФОРМАЦИЯ ПО ЭКСТРЕННОМУ СИГНАЛУ ПРИНЯТА\n\n"
                . "Класс: ".(string)$alert['class_name']."\n"
                . "Заявка №".$alertId."\n"
                . "Принял информацию: ".$acceptedByName."\n\n"
                . "Повторно реагировать на этот сигнал не требуется.";
            $maxSent = 0;
            $maxFailed = 0;
            foreach ($recipientsStmt->fetchAll(PDO::FETCH_COLUMN) as $maxUserId) {
                if (psyspace_max_send_user_message((int)$maxUserId,$teamMessage)) {
                    $maxSent++;
                } else {
                    $maxFailed++;
                    error_log('[PsySpace emergency alert] MAX acceptance notification failed for alert '.$alertId.'; recipient='.$maxUserId);
                }
            }
            if (!empty($alert['teacher_max_id'])) {
                $teacherMessage = "✅ ПСИХОЛОГИЧЕСКАЯ СЛУЖБА ПРИНЯЛА ЭКСТРЕННЫЙ СИГНАЛ\n\n"
                    . "Класс: ".(string)$alert['class_name']."\n"
                    . "Принял информацию: ".$acceptedByName."\n"
                    . "Специалист направляется к классу. Оставайтесь рядом с ребёнком.";
                if (!psyspace_max_send_user_message((int)$alert['teacher_max_id'],$teacherMessage)) {
                    error_log('[PsySpace emergency alert] MAX teacher confirmation failed for alert '.$alertId.'; teacher_max_id='.$alert['teacher_max_id']);
                }
            }
            psyspace_audit($pdo,$user,'emergency_alert.accept','emergency_assistance_alert',$alertId);
        }

        psyspace_json([
            'ok'=>true,'accepted_now'=>$acceptedNow,
            'alert'=>[
                'id'=>$alertId,'class_name'=>(string)$alert['class_name'],
                'status'=>'accepted','accepted_at'=>$alert['accepted_at'],
                'created_at_ts'=>(int)$alert['created_at_ts'],'accepted_at_ts'=>(int)$alert['accepted_at_ts'],'server_now_ts'=>(int)$alert['server_now_ts'],
                'accepted_by_id'=>(int)$alert['accepted_by_id'],
                'accepted_by_name'=>(string)($alert['accepted_by_name'] ?? '')
            ],
            'max_notifications'=>$acceptedNow ? ['sent'=>$maxSent ?? 0,'failed'=>$maxFailed ?? 0] : null
        ]);
    }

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
    $existingStmt = $pdo->prepare("SELECT id,class_name,status,created_at,accepted_at,UNIX_TIMESTAMP(created_at) AS created_at_ts,UNIX_TIMESTAMP(NOW()) AS server_now_ts FROM emergency_assistance_alerts WHERE teacher_id=:teacher_id AND status IN ('pending','accepted') ORDER BY id DESC LIMIT 1");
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
    $createdStmt = $pdo->prepare('SELECT created_at,UNIX_TIMESTAMP(created_at) AS created_at_ts,UNIX_TIMESTAMP(NOW()) AS server_now_ts FROM emergency_assistance_alerts WHERE id=:id LIMIT 1');
    $createdStmt->execute(['id'=>$alertId]);
    $createdAt = $createdStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $alert = ['id'=>$alertId,'class_name'=>(string)$class['name'],'status'=>'pending','created_at'=>(string)($createdAt['created_at'] ?? ''),'created_at_ts'=>(int)($createdAt['created_at_ts'] ?? 0),'server_now_ts'=>(int)($createdAt['server_now_ts'] ?? 0),'accepted_at'=>null];
    psyspace_json(['ok'=>true,'alert'=>$alert,'notified'=>$sent],201);
} catch (Throwable $e) {
    error_log('[PsySpace emergency alert] '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
