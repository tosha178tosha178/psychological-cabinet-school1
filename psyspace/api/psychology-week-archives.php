<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (!in_array((string)($user['role'] ?? ''), ['admin', 'psychologist'], true)) {
        psyspace_json(['ok'=>false,'error'=>'forbidden'],403);
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS psychology_week_archives (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        period_key VARCHAR(40) NOT NULL UNIQUE,
        title VARCHAR(190) NOT NULL,
        start_date DATE NOT NULL,
        end_date DATE NOT NULL,
        snapshot_json LONGTEXT NOT NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $rows = $pdo->query('SELECT id,period_key,title,start_date,end_date,created_at FROM psychology_week_archives ORDER BY start_date DESC')->fetchAll(PDO::FETCH_ASSOC);
        psyspace_json(['ok'=>true,'archives'=>$rows]);
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);
    }
    $body = psyspace_read_json();
    psyspace_require_csrf_header();
    $periodKey = trim((string)($body['period_key'] ?? ''));
    $title = trim((string)($body['title'] ?? ''));
    $start = (string)($body['start_date'] ?? '');
    $end = (string)($body['end_date'] ?? '');
    $snapshot = $body['snapshot'] ?? null;
    if (!preg_match('/^[a-zA-Z0-9._-]{3,40}$/',$periodKey) || $title==='' || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$end) || !is_array($snapshot)) {
        psyspace_json(['ok'=>false,'error'=>'invalid_archive_payload'],400);
    }
    $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if ($json===false || strlen($json)>5000000) psyspace_json(['ok'=>false,'error'=>'snapshot_too_large'],413);
    $stmt=$pdo->prepare('INSERT INTO psychology_week_archives(period_key,title,start_date,end_date,snapshot_json,created_by) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),start_date=VALUES(start_date),end_date=VALUES(end_date),snapshot_json=VALUES(snapshot_json),created_by=VALUES(created_by)');
    $stmt->execute([$periodKey,$title,$start,$end,$json,(int)$user['id']]);
    psyspace_json(['ok'=>true,'saved'=>true]);
} catch (Throwable $e) {
    error_log('[Psychology week archive] '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
