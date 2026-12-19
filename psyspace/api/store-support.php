<?php
declare(strict_types=1);
require_once __DIR__.'/_init.php';
require_once __DIR__.'/permissions.php';

psyspace_require_method('POST');
psyspace_check_same_origin();
if (($_SERVER['HTTP_X_PSYSPACE_CHAT'] ?? '') !== '1' ||
    ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') {
    psyspace_json(['ok'=>false],403);
}
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>24000) psyspace_json(['ok'=>false],413);

function chatQuery(PDO $db,string $sql,array $args=[]): PDOStatement {
    $q=$db->prepare($sql);
    $q->execute($args);
    return $q;
}
function chatSchema(PDO $db): void {
    try {
        $db->query('SELECT t.id FROM store_support_threads t JOIN store_support_messages m ON m.thread_id=t.id LEFT JOIN store_support_contacts c ON c.thread_id=t.id LIMIT 0');
    } catch (PDOException $e) {
        if ($e->getCode()!=='42S02') throw $e;
        $db->exec("CREATE TABLE IF NOT EXISTS store_support_threads (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            guest CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
            state ENUM('waiting','answered','closed') NOT NULL DEFAULT 'waiting',
            last_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            INDEX(state,last_id), INDEX(last_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS store_support_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            thread_id BIGINT UNSIGNED NOT NULL,
            author_id BIGINT UNSIGNED NULL,
            body TEXT NOT NULL, sent DATETIME NOT NULL,
            nonce CHAR(36) CHARACTER SET ascii NOT NULL,
            bucket CHAR(64) CHARACTER SET ascii NULL,
            UNIQUE(thread_id,nonce), INDEX(thread_id,id), INDEX(bucket,sent),
            FOREIGN KEY(thread_id) REFERENCES store_support_threads(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS store_support_contacts (
            thread_id BIGINT UNSIGNED PRIMARY KEY,
            guest_name VARCHAR(80) NOT NULL,
            phone VARCHAR(32) NOT NULL,
            email VARCHAR(254) NOT NULL,
            FOREIGN KEY(thread_id) REFERENCES store_support_threads(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}
function chatContact($input): ?array {
    if (!is_array($input)) return null;
    $name=is_string($input['name']??null)?trim($input['name']):'';
    $phone=is_string($input['phone']??null)?trim($input['phone']):'';
    $email=is_string($input['email']??null)?trim($input['email']):'';
    if (!preg_match('/\p{L}/u',$name) || preg_match('/[\p{C}<>]/u',$name) ||
        psyspace_text_length($name)>80 || ($phone==='' && $email==='')) return null;
    if ($phone!=='' && (strlen($phone)>32 || !preg_match('/^\+?[0-9 ()-]+$/D',$phone) ||
        !preg_match('/^[0-9]{7,15}$/D',preg_replace('/[^0-9]/','',$phone)))) return null;
    if ($email!=='' && (strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL))) return null;
    return [$name,$phone,$email];
}
// Dispatch only committed changes. MAX failures must not affect the chat response.
function chatNotifyAdmins(PDO $db, int $id, bool $first): void {
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    try {
        require_once __DIR__.'/max-lib.php';
        $ids=$db->query("SELECT DISTINCT m.max_user_id FROM psyspace_max_links m
            JOIN users u ON u.id=m.user_id
            WHERE u.is_active=1 AND u.role IN ('admin','administrator','school_admin')
            AND m.max_user_id>0")->fetchAll(PDO::FETCH_COLUMN);
        $title=$first?'Новое обращение':'Новый ответ посетителя';
        $message="💬 Поддержка витрины PsySpace\n$title · №$id\n\nОткрыть диалог\n"
            ."https://psysbor1.ru/psyspace/support-admin.html?thread=$id";
        foreach ($ids as $recipient) {
            try {
                if (psyspace_max_send_user_message((int)$recipient,$message)) continue;
            } catch (Throwable $e) {
                // A failed recipient should not prevent delivery to other administrators.
            }
            error_log("[PsySpace support] MAX delivery failed for thread $id");
        }
    } catch (Throwable $e) {
        error_log("[PsySpace support] MAX unavailable for thread $id");
    }
}
function guestKey(): string {
    $key=$_COOKIE['__Host-psyChat'] ?? '';
    if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D',$key)) {
        $key=bin2hex(random_bytes(32));
        setcookie('__Host-psyChat',$key,['expires'=>time()+2592000,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    }
    return hash('sha256',$key);
}
try {
    $data=psyspace_read_json();
    $action=$data['action'] ?? '';
    $staff=($data['staff'] ?? false)===true;
    $allowed=$staff?['list','read','send','close','reopen']:['read','send','detach'];
    if (!in_array($action,$allowed,true)) psyspace_json(['ok'=>false],400);
    $db=psyspace_db();
    $owner=null;
    $id=(int)($data['id'] ?? 0);
    if ($staff) {
        $user=psyspace_require_auth($db);
        if (!psyspace_is_admin($user)) psyspace_json(['ok'=>false],403);
        psyspace_require_csrf_header();
        $owner=(int)$user['id'];
        session_write_close();
    }
    chatSchema($db);
    if ($action==='list') {
        $filter=$data['filter'] ?? 'all';
        $where='1=1';
        $args=[];
        if (in_array($filter,['waiting','answered','closed'],true)) {
            $where.=' AND t.state=?';
            $args[]=$filter;
        }
        $search=trim((string)($data['search'] ?? ''));
        if ($search!=='') {
            $where.=' AND (t.id=? OR LOCATE(?,c.guest_name)>0 OR LOCATE(?,c.phone)>0 OR LOCATE(?,c.email)>0 OR EXISTS (SELECT 1 FROM store_support_messages s WHERE s.thread_id=t.id AND LOCATE(?,s.body)>0))';
            array_push($args,(int)ltrim($search,'№# '),$search,$search,$search,$search);
        }
        $offset=min(10000000,max(0,(int)($data['page'] ?? 0)))*30;
        $rows=chatQuery($db,"SELECT t.id,t.state,t.last_id,c.guest_name,LEFT(m.body,150) preview,UNIX_TIMESTAMP(m.sent) stamp
            FROM store_support_threads t JOIN store_support_messages m ON m.id=t.last_id LEFT JOIN store_support_contacts c ON c.thread_id=t.id
            WHERE $where ORDER BY t.last_id DESC LIMIT 31 OFFSET $offset",$args)->fetchAll();
        $totals=$db->query('SELECT state, COUNT(*) FROM store_support_threads GROUP BY state')->fetchAll(PDO::FETCH_KEY_PAIR);
        psyspace_json(['ok'=>true,'rows'=>array_slice($rows,0,30),'more'=>count($rows)>30,'counts'=>$totals]);
    }
    $guest=$staff?null:guestKey();
    if (!$staff && $action==='detach') {
        chatQuery($db,'UPDATE store_support_threads SET guest=? WHERE guest=? AND id=?',
            [bin2hex(random_bytes(32)),$guest,$id]);
        setcookie('__Host-psyChat','',['expires'=>1,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
        psyspace_json(['ok'=>true]);
    }
    $write=$action!=='read';
    if ($action==='send') {
        $body=is_string($data['text']??null)?trim($data['text']):'';
        $nonce=$data['nonce']??'';
        if ($body==='' || psyspace_text_length($body)>2000 || !is_string($nonce) ||
            !preg_match('/^[a-f0-9-]{32,36}$/D',$nonce)) psyspace_json(['ok'=>false],422);
        if (!$staff && empty($_COOKIE['__Host-psyChat'])) psyspace_json(['ok'=>false],428);
    }
    if ($write) $db->beginTransaction();
    if (!$staff && $write) {
        chatQuery($db,'INSERT INTO store_support_threads (guest) VALUES (?) ON DUPLICATE KEY UPDATE id=id',[$guest]);
    }
    $thread=chatQuery($db,'SELECT id,state,last_id FROM store_support_threads WHERE '.
        ($staff?'id=?':'guest=?').($write?' FOR UPDATE':''),[$staff?$id:$guest])->fetch();
    if (!$staff && $id && (!$thread || (int)$thread['id']!==$id)) {
        if ($write) $db->rollBack();
        psyspace_json(['ok'=>false],410);
    }
    if (!$thread) {
        if ($staff) psyspace_json(['ok'=>false],404);
        psyspace_json(['ok'=>true,'thread'=>null,'messages'=>[]]);
    }
    $id=(int)$thread['id'];
    $contactCols=$staff?'guest_name,phone,email':'thread_id';
    $contact=chatQuery($db,"SELECT $contactCols FROM store_support_contacts WHERE thread_id=?",[$id])->fetch();
    if (!$staff && $action==='send' && !$contact) {
        $fields=chatContact($data['contact']??null);
        if (!$fields) {
            $db->rollBack();
            psyspace_json(['ok'=>false,'error'=>'contact_required'],422);
        }
        chatQuery($db,'INSERT INTO store_support_contacts(thread_id,guest_name,phone,email) VALUES(?,?,?,?)',
            array_merge([$id],$fields));
        $contact=true;
    }
    if ($staff) $thread['contact']=$contact?:null;
    else $thread['has_contact']=(bool)$contact;
    $notify=false;
    if ($write) {
        if ($action==='send') {
            $duplicate=chatQuery($db,'SELECT id FROM store_support_messages WHERE thread_id=? AND nonce=?',[$id,$nonce])->fetchColumn();
            if (!$duplicate) {
                $bucket=null;
                if (!$staff) {
                    $bucket=hash('sha256',gmdate('Y-m-d').'|'.($_SERVER['REMOTE_ADDR']??''));
                    if (chatQuery($db,'SELECT COUNT(*) FROM store_support_messages WHERE bucket=? AND sent>NOW()-INTERVAL 1 MINUTE',[$bucket])->fetchColumn()>=30) {
                        $db->rollBack();
                        psyspace_json(['ok'=>false],429);
                    }
                }
                chatQuery($db,'INSERT INTO store_support_messages(thread_id,author_id,body,sent,nonce,bucket) VALUES(?,?,?,NOW(),?,?)',
                    [$id,$owner,$body,$nonce,$bucket]);
                // The thread row is locked: group consecutive visitor messages until a reply.
                $first=(int)$thread['last_id']===0;
                $notify=!$staff && ($first || $thread['state']!=='waiting');
                $thread['last_id']=(int)$db->lastInsertId();
                $thread['state']=$staff?'answered':'waiting';
            }
        } else {
            if ((int)($data['last']??0)!==(int)$thread['last_id']) {
                $db->rollBack();
                psyspace_json(['ok'=>false],409);
            }
            $thread['state']=$action==='close'?'closed':'waiting';
        }
        chatQuery($db,'UPDATE store_support_threads SET state=?,last_id=? WHERE id=?',[$thread['state'],$thread['last_id'],$id]);
        $db->commit();
        if ($notify) register_shutdown_function('chatNotifyAdmins',$db,$id,$first);
    }
    $before=max(0,(int)($data['before']??0));
    $after=max(0,(int)($data['after']??0));
    $messages=chatQuery($db,'SELECT id,author_id IS NOT NULL staff,body,UNIX_TIMESTAMP(sent) stamp
        FROM store_support_messages WHERE thread_id=? AND id>? AND id<=? ORDER BY id DESC LIMIT 61',
        [$id,$after,$before?$before-1:$thread['last_id']])->fetchAll();
    psyspace_json(['ok'=>true,'thread'=>$thread,'messages'=>array_reverse(array_slice($messages,0,60)),'more'=>count($messages)>60]);
} catch(Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('[PsySpace support] '.get_class($e).' '.$e->getCode());
    psyspace_json(['ok'=>false,'error'=>'support_unavailable'],500);
}
