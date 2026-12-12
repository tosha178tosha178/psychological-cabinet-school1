<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);
}
if ($method === 'POST') psyspace_check_same_origin();

function ea_staff(array $user): bool {
    return in_array((string)($user['role'] ?? ''), ['admin','administrator','school_admin','psychologist'], true);
}
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (!ea_staff($user)) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
    // Append-only work log shared by psychologist-created cases and teacher alerts.
    $pdo->exec("CREATE TABLE IF NOT EXISTS emergency_assistance_case_entries (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        source_type VARCHAR(24) NOT NULL,
        source_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        entry_type VARCHAR(32) NOT NULL DEFAULT 'note',
        entry_text TEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ea_entries_source (source_type, source_id, created_at),
        INDEX idx_ea_entries_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS emergency_assistance_alert_case_status (
        source_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        status VARCHAR(24) NOT NULL DEFAULT 'in_progress',
        closed_by BIGINT UNSIGNED NULL,
        closed_at TIMESTAMP NULL DEFAULT NULL,
        INDEX idx_ea_alert_case_status_closed_by (closed_by)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS emergency_assistance_case_details (
        source_type VARCHAR(24) NOT NULL, source_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL, details_json LONGTEXT NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (source_type, source_id), INDEX idx_ea_details_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if ($method === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $caseStmt = $pdo->query(
            "SELECT e.id,e.student_id,e.scenario_id,e.scenario_title,e.class_name,e.student_name,e.status,e.details_json,e.created_at,
                    u.full_name AS author_name,'case' AS source_type
             FROM emergency_assistance_cases e LEFT JOIN users u ON u.id=e.user_id
             ORDER BY e.created_at DESC,e.id DESC LIMIT 300"
        );
        $rows = $caseStmt->fetchAll();
        foreach ($rows as &$row) {
            $row['details'] = json_decode((string)$row['details_json'], true) ?: [];
            unset($row['details_json']);
            $row['status_label'] = $row['status'] === 'completed' ? 'Закрыт' : 'В работе';
        }
        unset($row);
        // Teacher emergency alerts are part of the same history, even when no
        // psychologist has yet opened and completed a separate assistance case.
        $alertStmt = $pdo->query(
            "SELECT a.id,a.class_name,a.status,a.created_at,a.accepted_at,
                    CASE WHEN a.accepted_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,a.created_at,a.accepted_at) ELSE NULL END AS response_time_seconds,
                    t.full_name AS author_name,COALESCE(p.full_name,'') AS accepted_by_name
             FROM emergency_assistance_alerts a
             LEFT JOIN users t ON t.id=a.teacher_id
             LEFT JOIN users p ON p.id=a.accepted_by
             ORDER BY a.created_at DESC,a.id DESC LIMIT 300"
        );
        $alertRows = $alertStmt->fetchAll(PDO::FETCH_ASSOC);
        $closureStmt = $pdo->prepare("SELECT status,closed_at,closed_by FROM emergency_assistance_alert_case_status WHERE source_id=:id LIMIT 1");
        foreach ($alertRows as $alert) {
            $closureStmt->execute(['id'=>(int)$alert['id']]);
            $closure = $closureStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $caseStatus = (string)($closure['status'] ?? 'in_progress');
            $label = $caseStatus === 'completed' ? 'Закрыт' : ($alert['status'] === 'accepted' ? 'В работе' : ([
                'pending'=>'Ожидает реакции',
                'delivery_failed'=>'Не удалось доставить уведомление',
                'cancelled'=>'Отменено классным руководителем'
            ][$alert['status']] ?? (string)$alert['status']));
            $rows[] = [
                'id'=>(int)$alert['id'],
                'scenario_id'=>'teacher_emergency',
                'scenario_title'=>'Экстренное обращение классного руководителя',
                'class_name'=>(string)$alert['class_name'],
                'student_name'=>'',
                'status'=>(string)$alert['status'],
                'status_label'=>$label,
                'case_status'=>$caseStatus,
                'case_closed_at'=>(string)($closure['closed_at'] ?? ''),
                'created_at'=>(string)$alert['created_at'],
                'author_name'=>(string)($alert['author_name'] ?? ''),
                'source_type'=>'teacher_alert',
                'response_time_seconds'=>$alert['response_time_seconds'] !== null ? max(0,(int)$alert['response_time_seconds']) : null,
                'details'=>[
                    'observations'=>[],
                    'safety'=>[],
                    'actions'=>[],
                    'contact'=>[],
                    'outcome'=>['accepted_at'=>$alert['accepted_at'],'accepted_by'=>(string)$alert['accepted_by_name']],
                    'notes'=>'Сигнал экстренной помощи направлен классным руководителем через кабинет.'
                ]
            ];
        }
        usort($rows, static function(array $a,array $b): int {
            $date = strcmp((string)$b['created_at'],(string)$a['created_at']);
            return $date !== 0 ? $date : ((int)$b['id'] <=> (int)$a['id']);
        });
        $rows = array_slice($rows,0,300);
        $entryStmt = $pdo->prepare("SELECT e.id,e.source_type,e.source_id,e.entry_type,e.entry_text,e.created_at,u.full_name AS author_name FROM emergency_assistance_case_entries e LEFT JOIN users u ON u.id=e.user_id WHERE (e.source_type='case' AND e.source_id=:case_id) OR (e.source_type='teacher_alert' AND e.source_id=:alert_id) ORDER BY e.created_at ASC,e.id ASC");
        $detailsStmt = $pdo->prepare('SELECT details_json FROM emergency_assistance_case_details WHERE source_type=:source_type AND source_id=:source_id');
        foreach ($rows as &$historyRow) {
            $entryStmt->execute(['case_id'=>(int)$historyRow['id'],'alert_id'=>(int)$historyRow['id']]);
            $historyRow['entries'] = $entryStmt->fetchAll(PDO::FETCH_ASSOC);
            $detailsStmt->execute(['source_type'=>(string)$historyRow['source_type'],'source_id'=>(int)$historyRow['id']]);
            $editableDetails = json_decode((string)($detailsStmt->fetchColumn() ?: ''), true);
            if (is_array($editableDetails)) {
                $baseDetails = $historyRow['details'] ?? [];
                if (isset($editableDetails['outcome']) && is_array($editableDetails['outcome']) && isset($baseDetails['outcome']) && is_array($baseDetails['outcome'])) {
                    $editableDetails['outcome'] = array_replace($baseDetails['outcome'], ['assessment'=>$editableDetails['outcome']]);
                }
                $historyRow['details'] = array_replace($baseDetails, $editableDetails);
            }
        }
        unset($historyRow);
        psyspace_audit($pdo,$user,'emergency_assistance.list','school',null);
        psyspace_json(['ok'=>true,'cases'=>$rows]);
    }
    $payload = psyspace_read_json();
    $token = (string)($payload['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $known = (string)($_SESSION['psyspace_csrf'] ?? '');
    if ($known === '' || $token === '' || !hash_equals($known,$token)) psyspace_json(['ok'=>false,'error'=>'csrf_failed'],403);
    $isAdmin = in_array((string)($user['role'] ?? ''), ['admin','administrator','school_admin'], true);
    if (($payload['action'] ?? '') === 'update_details') {
        $sourceType = (string)($payload['source_type'] ?? 'case'); $sourceId = (int)($payload['id'] ?? 0);
        if (!in_array($sourceType,['case','teacher_alert'],true) || $sourceId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_case_reference'],400);
        $exists = $pdo->prepare($sourceType === 'case' ? 'SELECT id FROM emergency_assistance_cases WHERE id=:id' : 'SELECT id FROM emergency_assistance_alerts WHERE id=:id');
        $exists->execute(['id'=>$sourceId]); if (!$exists->fetchColumn()) psyspace_json(['ok'=>false,'error'=>'case_not_found'],404);
        $incoming = $payload['details'] ?? null; if (!is_array($incoming)) psyspace_json(['ok'=>false,'error'=>'invalid_details'],400);
        $clean = [];
        foreach (['observations','safety','actions','contact','outcome'] as $field) {
            $value = $incoming[$field] ?? []; if (!is_array($value) || count($value)>40) psyspace_json(['ok'=>false,'error'=>'invalid_details'],400);
            $clean[$field]=[];
            foreach ($value as $item) { if (!is_string($item) || mb_strlen($item,'UTF-8')>2000) psyspace_json(['ok'=>false,'error'=>'invalid_details'],400); $item=trim($item); if($item!=='')$clean[$field][]=$item; }
        }
        $saveDetails=$pdo->prepare('INSERT INTO emergency_assistance_case_details (source_type,source_id,user_id,details_json) VALUES (:source_type,:source_id,:user_id,:details_json) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),details_json=VALUES(details_json),updated_at=CURRENT_TIMESTAMP');
        $saveDetails->execute(['source_type'=>$sourceType,'source_id'=>$sourceId,'user_id'=>(int)$user['id'],'details_json'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
        psyspace_audit($pdo,$user,'emergency_assistance.update_details',$sourceType==='case'?'emergency_assistance_case':'emergency_assistance_alert',$sourceId);
        psyspace_json(['ok'=>true,'updated'=>true]);
    }
    if (($payload['action'] ?? '') === 'add_entry' || ($payload['action'] ?? '') === 'update_status') {
        $sourceType = (string)($payload['source_type'] ?? 'case');
        $sourceId = (int)($payload['id'] ?? 0);
        if (!in_array($sourceType,['case','teacher_alert'],true) || $sourceId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_case_reference'],400);
        if ($sourceType === 'case') {
            $exists = $pdo->prepare('SELECT id FROM emergency_assistance_cases WHERE id=:id');
        } else {
            $exists = $pdo->prepare('SELECT id FROM emergency_assistance_alerts WHERE id=:id');
        }
        $exists->execute(['id'=>$sourceId]);
        if (!$exists->fetchColumn()) psyspace_json(['ok'=>false,'error'=>'case_not_found'],404);
        if (($payload['action'] ?? '') === 'add_entry') {
            $entryText = trim((string)($payload['entry_text'] ?? ''));
            $entryType = (string)($payload['entry_type'] ?? 'note');
            if ($entryText === '' || mb_strlen($entryText,'UTF-8') > 8000 || !in_array($entryType,['note','assessment','action','outcome','follow_up'],true)) psyspace_json(['ok'=>false,'error'=>'invalid_entry'],400);
            $ins = $pdo->prepare('INSERT INTO emergency_assistance_case_entries (source_type,source_id,user_id,entry_type,entry_text) VALUES (:source_type,:source_id,:user_id,:entry_type,:entry_text)');
            $ins->execute(['source_type'=>$sourceType,'source_id'=>$sourceId,'user_id'=>(int)$user['id'],'entry_type'=>$entryType,'entry_text'=>$entryText]);
            $entryId = (int)$pdo->lastInsertId();
            psyspace_audit($pdo,$user,'emergency_assistance.add_entry',$sourceType === 'case' ? 'emergency_assistance_case' : 'emergency_assistance_alert',$sourceId);
            psyspace_json(['ok'=>true,'entry_id'=>$entryId],201);
        }
        $newStatus = (string)($payload['status'] ?? '');
        if (!in_array($newStatus,['completed','follow_up'],true)) psyspace_json(['ok'=>false,'error'=>'invalid_status'],400);
        if ($sourceType === 'teacher_alert') {
            if ($newStatus !== 'completed') psyspace_json(['ok'=>false,'error'=>'invalid_status'],400);
            $upd = $pdo->prepare("INSERT INTO emergency_assistance_alert_case_status (source_id,status,closed_by,closed_at) VALUES (:id,'completed',:user_id,NOW()) ON DUPLICATE KEY UPDATE status='completed',closed_by=VALUES(closed_by),closed_at=NOW()");
            $upd->execute(['id'=>$sourceId,'user_id'=>(int)$user['id']]);
        } else {
            $upd = $pdo->prepare('UPDATE emergency_assistance_cases SET status=:status WHERE id=:id');
            $upd->execute(['status'=>$newStatus,'id'=>$sourceId]);
        }
        psyspace_audit($pdo,$user,'emergency_assistance.update_status',$sourceType === 'case' ? 'emergency_assistance_case' : 'emergency_assistance_alert',$sourceId);
        psyspace_json(['ok'=>true,'status'=>$newStatus]);
    }
    if (($payload['action'] ?? '') === 'delete_case') {
        if (!$isAdmin) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
        $caseId = (int)($payload['id'] ?? 0);
        if ($caseId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_case_id'],400);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo->prepare("DELETE FROM emergency_assistance_case_entries WHERE source_type='case' AND source_id=:id")->execute(['id'=>$caseId]);
        $pdo->prepare("DELETE FROM emergency_assistance_case_details WHERE source_type='case' AND source_id=:id")->execute(['id'=>$caseId]);
        $del = $pdo->prepare('DELETE FROM emergency_assistance_cases WHERE id=:id');
        $del->execute(['id'=>$caseId]);
        if ($del->rowCount() < 1) psyspace_json(['ok'=>false,'error'=>'case_not_found'],404);
        psyspace_audit($pdo,$user,'emergency_assistance.delete','emergency_assistance_case',$caseId);
        psyspace_json(['ok'=>true,'deleted_id'=>$caseId]);
    }
    if (($payload['action'] ?? '') === 'delete_alert') {
        if (!$isAdmin) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
        $alertId = (int)($payload['id'] ?? 0);
        if ($alertId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_alert_id'],400);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo->prepare("DELETE FROM emergency_assistance_case_entries WHERE source_type='teacher_alert' AND source_id=:id")->execute(['id'=>$alertId]);
        $pdo->prepare("DELETE FROM emergency_assistance_case_details WHERE source_type='teacher_alert' AND source_id=:id")->execute(['id'=>$alertId]);
        $pdo->prepare('DELETE FROM emergency_assistance_alert_case_status WHERE source_id=:id')->execute(['id'=>$alertId]);
        $del = $pdo->prepare('DELETE FROM emergency_assistance_alerts WHERE id=:id');
        $del->execute(['id'=>$alertId]);
        if ($del->rowCount() < 1) psyspace_json(['ok'=>false,'error'=>'alert_not_found'],404);
        psyspace_audit($pdo,$user,'emergency_assistance.delete_alert','emergency_assistance_alert',$alertId);
        psyspace_json(['ok'=>true,'deleted_id'=>$alertId]);
    }
    if (($payload['action'] ?? '') === 'delete_all') {
        if (!$isAdmin) psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $pdo->beginTransaction();
        try {
            $casesDeleted = $pdo->exec('DELETE FROM emergency_assistance_cases');
            $alertsDeleted = $pdo->exec('DELETE FROM emergency_assistance_alerts');
            $pdo->exec('DELETE FROM emergency_assistance_case_entries');
            $pdo->exec('DELETE FROM emergency_assistance_case_details');
            $pdo->exec('DELETE FROM emergency_assistance_alert_case_status');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        psyspace_audit($pdo,$user,'emergency_assistance.delete_all','school',null);
        psyspace_json(['ok'=>true,'deleted_cases'=>(int)$casesDeleted,'deleted_alerts'=>(int)$alertsDeleted]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $scenarioId = trim((string)($payload['scenario_id'] ?? 'other'));
    $scenarioTitle = trim((string)($payload['scenario_title'] ?? 'Другая ситуация'));
    $status = (string)($payload['status'] ?? 'completed');
    if (!preg_match('/^[a-z0-9_-]{1,40}$/',$scenarioId) || $scenarioTitle === '' || mb_strlen($scenarioTitle,'UTF-8') > 180 || !in_array($status,['completed','follow_up'],true)) {
        psyspace_json(['ok'=>false,'error'=>'invalid_case_data'],400);
    }
    $studentId = isset($payload['student_id']) && (int)$payload['student_id'] > 0 ? (int)$payload['student_id'] : null;
    $className = mb_substr(trim((string)($payload['class_name'] ?? '')),0,80,'UTF-8');
    $studentName = mb_substr(trim((string)($payload['student_name'] ?? '')),0,180,'UTF-8');
    if ($studentId !== null) {
        psyspace_require_student_access($pdo,$user,$studentId);
        $stmt = $pdo->prepare("SELECT s.display_name,c.name AS class_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL INNER JOIN classes c ON c.id=h.class_id AND c.is_active=1 WHERE s.id=:id AND s.is_active=1 LIMIT 1");
        $stmt->execute(['id'=>$studentId]);
        $student = $stmt->fetch();
        if (!$student) psyspace_json(['ok'=>false,'error'=>'student_not_found'],404);
        $studentName = (string)$student['display_name'];
        $className = (string)$student['class_name'];
    }
    $details = $payload['details'] ?? [];
    if (!is_array($details)) psyspace_json(['ok'=>false,'error'=>'invalid_details'],400);
    $json = json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if ($json === false || strlen($json) > 30000) psyspace_json(['ok'=>false,'error'=>'details_too_large'],400);
    $stmt = $pdo->prepare("INSERT INTO emergency_assistance_cases (user_id,student_id,scenario_id,scenario_title,class_name,student_name,status,details_json) VALUES (:user_id,:student_id,:scenario_id,:scenario_title,:class_name,:student_name,:status,:details)");
    $stmt->execute(['user_id'=>(int)$user['id'],'student_id'=>$studentId,'scenario_id'=>$scenarioId,'scenario_title'=>$scenarioTitle,'class_name'=>$className,'student_name'=>$studentName,'status'=>$status,'details'=>$json]);
    $id = (int)$pdo->lastInsertId();
    psyspace_audit($pdo,$user,'emergency_assistance.save','emergency_assistance_case',$id);
    psyspace_json(['ok'=>true,'id'=>$id],201);
} catch (Throwable $e) {
    error_log('[PsySpace emergency assistance] '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
