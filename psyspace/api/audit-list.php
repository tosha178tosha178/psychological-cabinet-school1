<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
psyspace_require_method('GET');
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    psyspace_require_permission($pdo, $user, 'audit.view');
    $stmt = $pdo->query(
        'SELECT a.id, a.user_id, u.full_name AS user_name, a.action, a.entity_type, a.entity_id, a.created_at
         FROM audit_log a
         LEFT JOIN users u ON u.id = a.user_id
         ORDER BY a.id DESC
         LIMIT 200'
    );
    psyspace_json(['ok' => true, 'events' => $stmt->fetchAll()]);
} catch (Throwable $e) {
    error_log('[PsySpace] Audit list failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
