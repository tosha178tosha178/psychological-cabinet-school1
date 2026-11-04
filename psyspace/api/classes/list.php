<?php
declare(strict_types=1);

require_once __DIR__ . '/../_init.php';
require_once __DIR__ . '/../permissions.php';

psyspace_require_method('GET');

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    psyspace_require_permission($pdo, $user, 'classes.view');

    if (psyspace_is_admin($user)) {
        $stmt = $pdo->query(
            'SELECT id, name, academic_year
             FROM classes
             WHERE is_active = 1
             ORDER BY name'
        );
    } else {
        $stmt = $pdo->prepare(
            'SELECT c.id, c.name, c.academic_year
             FROM classes c
             INNER JOIN user_class_access a ON a.class_id = c.id
             WHERE a.user_id = :user_id
               AND c.is_active = 1
             ORDER BY c.name'
        );
        $stmt->execute(['user_id' => (int)$user['id']]);
    }

    $classes = $stmt->fetchAll();
    psyspace_json(['ok' => true, 'classes' => $classes]);
} catch (Throwable $e) {
    error_log('[PsySpace] Class list failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
