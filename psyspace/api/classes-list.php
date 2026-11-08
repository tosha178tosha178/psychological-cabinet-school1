<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
psyspace_require_method('GET');
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    // Release the PHP session lock before database work so parallel search requests do not queue.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    psyspace_require_permission($pdo, $user, 'classes.view');
    if (psyspace_is_admin($user) || ($user['role'] ?? '') === 'psychologist') {
        $stmt = $pdo->query('SELECT id, name, academic_year FROM classes WHERE is_active = 1 ORDER BY CAST(name AS UNSIGNED), name');
    } else {
        $stmt = $pdo->prepare('SELECT c.id, c.name, c.academic_year FROM classes c INNER JOIN user_class_access a ON a.class_id = c.id WHERE a.user_id = :user_id AND c.is_active = 1 ORDER BY CAST(c.name AS UNSIGNED), c.name');
        $stmt->execute(['user_id' => (int)$user['id']]);
    }
    psyspace_json(['ok' => true, 'classes' => $stmt->fetchAll()]);
} catch (Throwable $e) {
    error_log('[PsySpace] Class list failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
