<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
psyspace_require_method('GET');
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (!in_array((string)($user['role'] ?? ''), ['admin','psychologist'], true)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) psyspace_json(['ok' => false, 'error' => 'invalid_consultation'], 400);
    $stmt = $pdo->prepare('SELECT protocol_path FROM consultations WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => (int)$id]);
    $path = $stmt->fetchColumn();
    if (!$path) psyspace_json(['ok' => false, 'error' => 'file_not_found'], 404);
    $base = realpath(dirname(__DIR__) . '/private/consultation-protocols');
    $file = $base ? realpath($base . DIRECTORY_SEPARATOR . basename((string)$path)) : false;
    if (!$base || !$file || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file)) {
        psyspace_json(['ok' => false, 'error' => 'file_not_found'], 404);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file) ?: 'application/octet-stream';
    if (!in_array($mime, ['application/pdf','image/jpeg','image/png'], true)) psyspace_json(['ok' => false, 'error' => 'invalid_file'], 415);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($file));
    header('Content-Disposition: inline; filename="consultation-protocol-' . (int)$id . '.' . pathinfo($file, PATHINFO_EXTENSION) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
} catch (Throwable $e) {
    error_log('[PsySpace] Consultation protocol failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
