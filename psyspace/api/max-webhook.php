<?php
declare(strict_types=1);

// MAX webhook: no browser session or CSRF; authenticate using the subscription secret.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $cfg = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
    $maxCfg = is_array($cfg) && isset($cfg['max']) && is_array($cfg['max']) ? $cfg['max'] : [];
    $expected = (string)($maxCfg['webhook_secret'] ?? '');
    $provided = (string)($_SERVER['HTTP_X_MAX_BOT_API_SECRET'] ?? '');
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        http_response_code(401);
        echo json_encode(['ok' => false]);
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['ok' => false]);
        exit;
    }
    $raw = file_get_contents('php://input');
    $update = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($update)) {
        http_response_code(400);
        echo json_encode(['ok' => false]);
        exit;
    }

    // Acknowledge quickly; process only the one-time account-link event.
    http_response_code(200);
    echo json_encode(['ok' => true]);
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();

    $type = (string)($update['update_type'] ?? $update['type'] ?? '');

    // MAX callback: acknowledge the button press in MAX and notify the class teacher.
    if ($type === 'message_callback') {
        require_once __DIR__ . '/db.php';
        require_once __DIR__ . '/max-lib.php';
        $callback = is_array($update['callback'] ?? null) ? $update['callback'] : [];
        $callbackPayload = trim((string)($callback['payload'] ?? ''));
        $callbackId = trim((string)($callback['callback_id'] ?? ''));
        $maxUserId = filter_var($callback['user']['user_id'] ?? null, FILTER_VALIDATE_INT);

        if ($callbackId === '') {
            error_log('[MAX emergency] Callback received without callback_id.');
            exit;
        }

        try {
            // Testing request decision: first psychologist/admin to press a button wins.
        if (preg_match('/^tr_(accept|reject):([1-9][0-9]*):([a-f0-9]{48})$/', $callbackPayload, $testingMatch)
            && $maxUserId && $maxUserId > 0) {
            require_once __DIR__ . '/notifications-lib.php';
            $pdo = psyspace_db();
            $staffStmt = $pdo->prepare(
                "SELECT u.id,u.role,u.full_name FROM psyspace_max_links m
                 INNER JOIN users u ON u.id=m.user_id
                 WHERE m.max_user_id=:max_user_id AND u.is_active=1
                   AND u.role IN ('admin','administrator','school_admin','psychologist') LIMIT 1"
            );
            $staffStmt->execute(['max_user_id'=>(int)$maxUserId]);
            $staff = $staffStmt->fetch(PDO::FETCH_ASSOC);
            if (!$staff) {
                psyspace_max_answer_callback($callbackId, '⛔ Принимать решения по заявкам могут только психологи и администраторы.', 'Недостаточно прав.');
                exit;
            }
            $decision = $testingMatch[1] === 'accept' ? 'approved' : 'rejected';
            $requestId = (int)$testingMatch[2];
            $tokenHash = hash('sha256', $testingMatch[3]);
            try {
                // Run schema adjustments before the row-lock transaction: MySQL DDL implicitly commits.
                if ($testingMatch[1] === 'accept') {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS calendar_event_classes (
                        event_id BIGINT UNSIGNED NOT NULL,
                        class_id BIGINT UNSIGNED NOT NULL,
                        PRIMARY KEY (event_id,class_id),
                        KEY idx_calendar_event_classes_class (class_id)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    $visibilityColumn = $pdo->query("SHOW COLUMNS FROM calendar_events LIKE 'visibility'")->fetch(PDO::FETCH_ASSOC);
                    $visibilityType = strtolower((string)($visibilityColumn['Type'] ?? ''));
                    preg_match('/varchar\\((\\d+)\\)/', $visibilityType, $visibilityLength);
                    if ($visibilityColumn && (
                        stripos($visibilityType, 'enum(') === 0
                        || (isset($visibilityLength[1]) && (int)$visibilityLength[1] < 24)
                    )) {
                        $pdo->exec("ALTER TABLE calendar_events MODIFY visibility VARCHAR(24) NOT NULL DEFAULT 'private'");
                    }
                }
                $pdo->beginTransaction();
                $requestStmt = $pdo->prepare(
                    "SELECT * FROM testing_requests WHERE id=:id AND callback_token_hash=:token_hash LIMIT 1 FOR UPDATE"
                );
                $requestStmt->execute(['id'=>$requestId,'token_hash'=>$tokenHash]);
                $request = $requestStmt->fetch(PDO::FETCH_ASSOC);
                if (!$request || $request['status'] !== 'pending') {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $statusStmt = $pdo->prepare(
                        "SELECT r.status,u.full_name FROM testing_requests r LEFT JOIN users u ON u.id=r.decided_by WHERE r.id=:id LIMIT 1"
                    );
                    $statusStmt->execute(['id'=>$requestId]);
                    $current = $statusStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    $statusText = ($current['status'] ?? '') === 'approved'
                        ? 'Заявка уже одобрена специалистом: ' . (string)($current['full_name'] ?: 'психолог') . '.'
                        : ((($current['status'] ?? '') === 'rejected') ? 'Заявка уже отклонена.' : 'Заявка не найдена или кнопка устарела.');
                    psyspace_max_answer_callback($callbackId, 'ℹ️ ' . $statusText, 'Заявка уже обработана.');
                    exit;
                }

                $requesterId = (int)$request['requester_id'];
                $classId = (int)$request['class_id'];
                $className = (string)$request['class_name'];
                $targetStudentIds = json_decode((string)($request['student_ids_json'] ?? ''), true);
                $targetStudentIds = is_array($targetStudentIds) ? array_values(array_unique(array_filter(array_map('intval', $targetStudentIds), static fn($id) => $id > 0))) : [];
                $participantNames = [];
                if ($targetStudentIds) {
                    $marks = implode(',', array_fill(0, count($targetStudentIds), '?'));
                    $participantStmt = $pdo->prepare('SELECT display_name FROM students WHERE is_active=1 AND id IN (' . $marks . ') ORDER BY display_name');
                    $participantStmt->execute($targetStudentIds);
                    $participantNames = array_map('strval', $participantStmt->fetchAll(PDO::FETCH_COLUMN));
                }
                $participantsLabel = $participantNames ? implode(', ', $participantNames) : 'весь класс';
                $requesterNameStmt = $pdo->prepare('SELECT full_name FROM users WHERE id=:id LIMIT 1');
                $requesterNameStmt->execute(['id'=>(int)$request['requester_id']]);
                $requesterName = trim((string)($requesterNameStmt->fetchColumn() ?: 'Классный руководитель'));
                $methodTitle = (string)$request['method_title'];
                $startAt = (string)$request['start_at'];
                $decisionBy = (int)$staff['id'];
                $decisionName = trim((string)$staff['full_name']);
                if ($decisionName === '') $decisionName = 'Психологическая служба';
                $eventId = null;
                if ($decision === 'approved') {
                    $details = "Методика: " . $methodTitle
                        . "\nКласс: " . $className
                        . "\nУчастники: " . $participantsLabel
                        . "\nЗапросил: " . $requesterName
                        . "\nПодтвердил: " . $decisionName
                        . "\nСтатус: подтверждено психологической службой.";
                    $eventStmt = $pdo->prepare(
                        "INSERT INTO calendar_events (owner_id,visibility,title,details,start_at,end_at,all_day)
                         VALUES (:owner_id,'classes',:title,:details,:start_at,NULL,0)"
                    );
                    $eventStmt->execute([
                        'owner_id'=>$decisionBy,'title'=>'Тестирование · '.$className,
                        'details'=>$details,'start_at'=>$startAt
                    ]);
                    $eventId = (int)$pdo->lastInsertId();
                    $pdo->prepare('INSERT INTO calendar_event_classes (event_id,class_id) VALUES (:event_id,:class_id)')
                        ->execute(['event_id'=>$eventId,'class_id'=>$classId]);
                }
                $update = $pdo->prepare(
                    "UPDATE testing_requests SET status=:status,decided_by=:decided_by,decided_at=NOW(),calendar_event_id=:event_id
                     WHERE id=:id AND status='pending'"
                );
                $update->execute([
                    'status'=>$decision,'decided_by'=>$decisionBy,'event_id'=>$eventId,
                    'id'=>$requestId
                ]);
                if ($update->rowCount() !== 1) {
                    $pdo->rollBack();
                    psyspace_max_answer_callback($callbackId, 'Заявка уже обработана другим специалистом.', 'Заявка уже обработана.');
                    exit;
                }
                $pdo->commit();

                $requesterStmt = $pdo->prepare('SELECT id,full_name FROM users WHERE id=:id LIMIT 1');
                $requesterStmt->execute(['id'=>$requesterId]);
                $requester = $requesterStmt->fetch(PDO::FETCH_ASSOC) ?: ['id'=>$requesterId,'full_name'=>'Классный руководитель'];
                $dateLabel = date('d.m.Y H:i', strtotime($startAt));
                $staffRecipients = psyspace_notification_staff_ids($pdo);
                $teacherRecipients = psyspace_notification_class_teacher_ids($pdo, [$classId]);
                if ($decision === 'approved') {
                    $message = 'Запланированное тестирование подтверждено психологом ' . $decisionName
                        . '. Класс: ' . $className . ' · Методика: ' . $methodTitle . ' · Участники: ' . $participantsLabel . ' · ' . $dateLabel . '.';
                    psyspace_notification_store($pdo, $staff, 'testing_request_approved',
                        'Тестирование подтверждено', $message, 'calendar', (int)$eventId,
                        array_merge($staffRecipients, $teacherRecipients, [$requesterId]));
                    $teacherMaxStmt = $pdo->prepare('SELECT max_user_id FROM psyspace_max_links WHERE user_id=:id LIMIT 1');
                    $teacherMaxStmt->execute(['id'=>$requesterId]);
                    $teacherMaxId = (int)($teacherMaxStmt->fetchColumn() ?: 0);
                    if ($teacherMaxId > 0) psyspace_max_send_user_message($teacherMaxId, "✅ ЗАЯВКА НА ТЕСТИРОВАНИЕ ОДОБРЕНА\n\nКласс: ".$className."\nМетодика: ".$methodTitle."\nУчастники: ".$participantsLabel."\nУчастники: ".$participantsLabel."\nДата: ".$dateLabel."\nПодтвердил: ".$decisionName);
                    $resultMessage = "✅ ЗАЯВКА ОДОБРЕНА\n\nКласс: ".$className."\nМетодика: ".$methodTitle."\nУчастники: ".$participantsLabel."\nДата: ".$dateLabel."\nПодтвердил: ".$decisionName."\n\nСобытие добавлено в календарь психологической службы и соответствующего класса.";
                } else {
                    $message = 'Заявка на тестирование отклонена психологом ' . $decisionName
                        . '. Класс: ' . $className . ' · Методика: ' . $methodTitle . ' · Участники: ' . $participantsLabel . ' · ' . $dateLabel . '.';
                    psyspace_notification_store($pdo, $staff, 'testing_request_rejected',
                        'Заявка на тестирование отклонена', $message, 'diagnostics', $requestId,
                        array_merge($staffRecipients, [$requesterId]));
                    $teacherMaxStmt = $pdo->prepare('SELECT max_user_id FROM psyspace_max_links WHERE user_id=:id LIMIT 1');
                    $teacherMaxStmt->execute(['id'=>$requesterId]);
                    $teacherMaxId = (int)($teacherMaxStmt->fetchColumn() ?: 0);
                    if ($teacherMaxId > 0) psyspace_max_send_user_message($teacherMaxId, "❌ ЗАЯВКА НА ТЕСТИРОВАНИЕ ОТКЛОНЕНА\n\nКласс: ".$className."\nМетодика: ".$methodTitle."\nУчастники: ".$participantsLabel."\nДата: ".$dateLabel."\nРешение принял: ".$decisionName);
                    $resultMessage = "❌ ЗАЯВКА ОТКЛОНЕНА\n\nКласс: ".$className."\nМетодика: ".$methodTitle."\nУчастники: ".$participantsLabel."\nДата: ".$dateLabel."\nРешение принял: ".$decisionName;
                }
                // Update every other MAX-linked specialist so the original action is no longer actionable.
                $others = $pdo->prepare(
                    "SELECT DISTINCT m.max_user_id FROM psyspace_max_links m
                     INNER JOIN users u ON u.id=m.user_id
                     WHERE u.is_active=1 AND u.role IN ('admin','administrator','school_admin','psychologist')
                       AND u.id<>:decider AND m.max_user_id IS NOT NULL"
                );
                $others->execute(['decider'=>$decisionBy]);
                foreach ($others->fetchAll(PDO::FETCH_COLUMN) as $otherId) psyspace_max_send_user_message((int)$otherId, $resultMessage);
                psyspace_max_answer_callback($callbackId, $resultMessage, $decision === 'approved' ? 'Заявка одобрена.' : 'Заявка отклонена.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('[MAX testing request] Callback processing failed: '.$e->getMessage());
                psyspace_max_answer_callback($callbackId, '⛔ Не удалось обработать заявку из-за ошибки сервера. Откройте психологический кабинет и проверьте заявку.', 'Ошибка обработки заявки.');
            }
            exit;
        }

        if (!preg_match('/^ea_accept:([1-9][0-9]*):([a-f0-9]{48})$/', $callbackPayload, $match)
                || !$maxUserId || $maxUserId < 1) {
                psyspace_max_answer_callback($callbackId, '⛔ Не удалось подтвердить экстренный сигнал: данные кнопки некорректны. Откройте кабинет и свяжитесь с инициатором.', 'Не удалось подтвердить сигнал.');
                exit;
            }

            $pdo = psyspace_db();
            $staffStmt = $pdo->prepare(
                "SELECT u.id,u.role FROM psyspace_max_links m
                 INNER JOIN users u ON u.id=m.user_id
                 WHERE m.max_user_id=:max_user_id AND u.is_active=1
                   AND u.role IN ('admin','administrator','school_admin','psychologist')
                 LIMIT 1"
            );
            $staffStmt->execute(['max_user_id'=>(int)$maxUserId]);
            $staff = $staffStmt->fetch(PDO::FETCH_ASSOC);
            if (!$staff) {
                psyspace_max_answer_callback($callbackId, '⛔ Подтвердить экстренный вызов могут только психолог или администратор.', 'Недостаточно прав.');
                exit;
            }

            $alertId = (int)$match[1];
            $tokenHash = hash('sha256', $match[2]);
            $accept = $pdo->prepare(
                "UPDATE emergency_assistance_alerts
                 SET status='accepted',accepted_by=:accepted_by,accepted_at=NOW()
                 WHERE id=:id AND status='pending' AND accept_token_hash=:token_hash"
            );
            $accept->execute(['accepted_by'=>(int)$staff['id'],'id'=>$alertId,'token_hash'=>$tokenHash]);

            if ($accept->rowCount() === 1) {
                // Inform all other MAX-linked specialists that this signal is already accepted.
                $acceptedByStmt = $pdo->prepare('SELECT full_name FROM users WHERE id=:id LIMIT 1');
                $acceptedByStmt->execute(['id'=>(int)$staff['id']]);
                $acceptedByName = trim((string)($acceptedByStmt->fetchColumn() ?: ''));
                if ($acceptedByName === '') $acceptedByName = 'Психологическая служба';

                $alertInfoStmt = $pdo->prepare('SELECT class_name FROM emergency_assistance_alerts WHERE id=:id LIMIT 1');
                $alertInfoStmt->execute(['id'=>$alertId]);
                $acceptedClassName = (string)($alertInfoStmt->fetchColumn() ?: 'неизвестный класс');

                $otherRecipientsStmt = $pdo->prepare(
                    "SELECT DISTINCT m.max_user_id
                     FROM psyspace_max_links m
                     INNER JOIN users u ON u.id=m.user_id
                     WHERE u.is_active=1
                       AND u.role IN ('admin','administrator','school_admin','psychologist')
                       AND m.max_user_id IS NOT NULL
                       AND u.id<>:accepted_by"
                );
                $otherRecipientsStmt->execute(['accepted_by'=>(int)$staff['id']]);
                $otherRecipients = $otherRecipientsStmt->fetchAll(PDO::FETCH_COLUMN);
                $teamMessage = "✅ ИНФОРМАЦИЯ ПО ЭКСТРЕННОМУ СИГНАЛУ ПРИНЯТА\n\n"
                    . "Класс: ".$acceptedClassName."\n"
                    . "Заявка №".$alertId."\n"
                    . "Принял информацию: ".$acceptedByName."\n\n"
                    . "Повторно реагировать на этот сигнал не требуется.";
                foreach ($otherRecipients as $otherMaxUserId) {
                    psyspace_max_send_user_message((int)$otherMaxUserId, $teamMessage);
                }

                $teacherStmt = $pdo->prepare(
                    "SELECT a.class_name,u.full_name,m.max_user_id
                     FROM emergency_assistance_alerts a
                     INNER JOIN users u ON u.id=a.teacher_id
                     LEFT JOIN psyspace_max_links m ON m.user_id=u.id
                     WHERE a.id=:id LIMIT 1"
                );
                $teacherStmt->execute(['id'=>$alertId]);
                $teacher = $teacherStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $className = (string)($teacher['class_name'] ?? 'неизвестный класс');
                $teacherMessage = "✅ ПСИХОЛОГИЧЕСКАЯ СЛУЖБА ПРИНЯЛА ЭКСТРЕННЫЙ СИГНАЛ\n\n"
                    . "Класс: ".$className."\n"
                    . "Специалист подтвердил получение сигнала в MAX и направляется к классу. Оставайтесь рядом с ребёнком и следуйте инструкциям в кабинете.";
                $teacherNotified = !empty($teacher['max_user_id'])
                    ? psyspace_max_send_user_message((int)$teacher['max_user_id'], $teacherMessage)
                    : false;

                psyspace_max_answer_callback(
                    $callbackId,
                    "✅ ИНФОРМАЦИЯ ПРИНЯТА\n\nКласс: ".$className."\nПсихологическая служба подтвердила получение экстренного сигнала."
                        . ($teacherNotified ? "\nКлассному руководителю отправлено сообщение в MAX." : "\nНе удалось отправить отдельное сообщение классному руководителю в MAX; статус заявки сохранён в кабинете."),
                    'Подтверждение принято.'
                );
            } else {
                $check = $pdo->prepare(
                    'SELECT a.status,u.full_name AS accepted_by_name
                     FROM emergency_assistance_alerts a
                     LEFT JOIN users u ON u.id=a.accepted_by
                     WHERE a.id=:id LIMIT 1'
                );
                $check->execute(['id'=>$alertId]);
                $current = $check->fetch(PDO::FETCH_ASSOC) ?: [];
                $currentStatus = (string)($current['status'] ?? '');
                if ($currentStatus === 'accepted') {
                    $acceptedByName = trim((string)($current['accepted_by_name'] ?? ''));
                    if ($acceptedByName === '') $acceptedByName = 'другой специалист';
                    psyspace_max_answer_callback(
                        $callbackId,
                        "ℹ️ ЭТОТ ЭКСТРЕННЫЙ СИГНАЛ УЖЕ ПРИНЯТ\n\nИнформацию принял: ".$acceptedByName."\nПовторно реагировать на этот сигнал не требуется.",
                        'Сигнал уже принят.'
                    );
                } else {
                    psyspace_max_answer_callback($callbackId, '⛔ Не удалось подтвердить сигнал: заявка не найдена или кнопка устарела. Проверьте актуальную заявку в кабинете и свяжитесь с классным руководителем.', 'Не удалось подтвердить сигнал.');
                    error_log('[MAX emergency] Callback did not match a pending alert. Alert ID: '.$alertId);
                }
            }
        } catch (Throwable $e) {
            error_log('[MAX emergency] Callback processing failed: '.$e->getMessage());
            psyspace_max_answer_callback($callbackId, '⛔ Не удалось подтвердить экстренный сигнал из-за ошибки сервера. Свяжитесь с классным руководителем напрямую и повторите проверку в кабинете.', 'Ошибка подтверждения.');
        }
        exit;
    }

    if ($type !== 'bot_started') exit;
    $payload = trim((string)($update['payload'] ?? ''));
    // Storefront login is isolated from the existing school-staff account-link flow.
    if (preg_match('/^store_([a-f0-9]{48})$/', $payload, $sm)) {
        require_once __DIR__ . '/db.php';
        $sp = psyspace_db();
        $mid = filter_var($update['user']['user_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$mid || $mid < 1) exit;
        $su = is_array($update['user'] ?? null) ? $update['user'] : [];
        $sn = trim((string)($su['name'] ?? $su['first_name'] ?? 'Пользователь MAX'));
        if ($sn === '') $sn = 'Пользователь MAX';
        $sa = trim((string)($su['avatar_url'] ?? ''));
        if ($sa !== '' && (!filter_var($sa, FILTER_VALIDATE_URL) || strtolower((string)parse_url($sa, PHP_URL_SCHEME)) !== 'https')) $sa = '';
        $q = $sp->prepare('UPDATE psyspace_store_auth_challenges SET max_user_id=:m,display_name=:n,avatar_url=:a,confirmed_at=NOW() WHERE token_hash=:h AND confirmed_at IS NULL AND consumed_at IS NULL AND expires_at>NOW()');
        $q->execute(['m'=>(int)$mid,'n'=>mb_substr($sn,0,190),'a'=>$sa !== '' ? $sa : null,'h'=>hash('sha256',$sm[1])]);
        if ($q->rowCount() > 0) {
            require_once __DIR__ . '/max-lib.php';
            $ticket = bin2hex(random_bytes(32));
            $ticketStmt = $sp->prepare('INSERT INTO psyspace_store_login_links(token_hash,max_user_id,display_name,avatar_url,expires_at) VALUES(:h,:m,:n,:a,DATE_ADD(NOW(),INTERVAL 15 MINUTE))');
            $ticketStmt->execute(['h'=>hash('sha256',$ticket),'m'=>(int)$mid,'n'=>mb_substr($sn,0,190),'a'=>$sa !== '' ? $sa : null]);
            $cabinetUrl = 'https://psysbor1.ru/psyspace/store/?ticket=' . $ticket;
            psyspace_max_send_user_message((int)$mid, "✅ Вход подтверждён!\\n\\nЛичный кабинет уже готов. Перейдите по ссылке, чтобы открыть профиль, посмотреть баланс и свои покупки:\\n" . $cabinetUrl . "\\n\\nСсылка действует 15 минут и может быть использована один раз.");
        }
        exit;
    }
    $maxUserId = filter_var($update['user']['user_id'] ?? null, FILTER_VALIDATE_INT);
    if ($payload === '' || !$maxUserId || $maxUserId < 1 || strlen($payload) > 128) exit;

    require_once __DIR__ . '/db.php';
    $pdo = psyspace_db();
    $hash = hash('sha256', $payload);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, user_id FROM psyspace_max_link_codes
             WHERE code_hash = :code_hash AND consumed_at IS NULL AND expires_at > NOW()
             LIMIT 1 FOR UPDATE'
        );
        $stmt->execute(['code_hash' => $hash]);
        $code = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$code) {
            $pdo->rollBack();
            exit;
        }
        $pdo->prepare('DELETE FROM psyspace_max_links WHERE max_user_id = :max_user_id')
            ->execute(['max_user_id' => (int)$maxUserId]);
        $pdo->prepare(
            'INSERT INTO psyspace_max_links (user_id, max_user_id, linked_at)
             VALUES (:user_id, :max_user_id, NOW())
             ON DUPLICATE KEY UPDATE max_user_id = VALUES(max_user_id), linked_at = NOW()'
        )->execute(['user_id' => (int)$code['user_id'], 'max_user_id' => (int)$maxUserId]);
        $pdo->prepare('UPDATE psyspace_max_link_codes SET consumed_at = NOW() WHERE id = :id')
            ->execute(['id' => (int)$code['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[MAX] Webhook account-link processing failed.');
    }
} catch (Throwable $e) {
    error_log('[MAX] Webhook rejected due to internal error.');
    if (!headers_sent()) http_response_code(500);
    echo json_encode(['ok' => false]);
}
