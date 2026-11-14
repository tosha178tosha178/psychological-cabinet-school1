<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

if ($method === 'POST') {
    psyspace_check_same_origin();
}

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $userId = (int)$user['id'];
    $isAdmin = psyspace_is_admin($user);

    if ($method === 'GET') {
        // Освобождаем PHP session lock до чтения общей библиотеки.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $stmt = $pdo->query(
            'SELECT
                m.id,
                m.title,
                m.audience,
                m.material_type AS type,
                m.summary,
                m.body,
                m.created_by,
                m.created_at,
                COALESCE(NULLIF(u.full_name, \'\'), u.login) AS author_name
             FROM psyspace_library_materials m
             LEFT JOIN users u ON u.id = m.created_by
             ORDER BY m.created_at DESC, m.id DESC
             LIMIT 500'
        );
        $materials = [];
        foreach ($stmt->fetchAll() as $row) {
            $row['id'] = (int)$row['id'];
            $row['created_by'] = (int)$row['created_by'];
            $row['can_delete'] = $isAdmin || $row['created_by'] === $userId;
            $materials[] = $row;
        }

        psyspace_json(['ok' => true, 'materials' => $materials]);
    }

    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $action = (string)($input['action'] ?? '');

    if ($action === 'create') {
        $title = trim((string)($input['title'] ?? ''));
        $audience = trim((string)($input['audience'] ?? ''));
        $type = trim((string)($input['type'] ?? ''));
        $summary = trim((string)($input['summary'] ?? ''));
        $body = trim((string)($input['body'] ?? ''));

        $allowedAudiences = ['Учащиеся', 'Родители', 'Педагоги', 'Специалисты', 'Все аудитории'];
        $allowedTypes = ['Памятка', 'Рекомендации', 'Инструкция', 'Информационная карточка'];

        if (
            $title === ''
            || psyspace_text_length($title) > 180
            || !in_array($audience, $allowedAudiences, true)
            || !in_array($type, $allowedTypes, true)
            || psyspace_text_length($summary) > 500
            || $body === ''
            || psyspace_text_length($body) > 30000
        ) {
            psyspace_json(['ok' => false, 'error' => 'invalid_material'], 400);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO psyspace_library_materials
                (title, audience, material_type, summary, body, created_by)
             VALUES
                (:title, :audience, :material_type, :summary, :body, :created_by)'
        );
        $stmt->execute([
            'title' => $title,
            'audience' => $audience,
            'material_type' => $type,
            'summary' => $summary !== '' ? $summary : null,
            'body' => $body,
            'created_by' => $userId,
        ]);

        $id = (int)$pdo->lastInsertId();
        $created = $pdo->prepare(
            'SELECT id, title, audience, material_type AS type, summary, body,
                    created_by, created_at
             FROM psyspace_library_materials
             WHERE id = :id
             LIMIT 1'
        );
        $created->execute(['id' => $id]);
        $material = $created->fetch();
        if (!$material) {
            throw new RuntimeException('Created library material could not be read.');
        }

        $material['id'] = (int)$material['id'];
        $material['created_by'] = (int)$material['created_by'];
        $material['author_name'] = (string)($user['full_name'] ?: $user['login']);
        $material['can_delete'] = true;

        psyspace_json(['ok' => true, 'material' => $material], 201);
    }

    if ($action === 'delete') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || $id < 1) {
            psyspace_json(['ok' => false, 'error' => 'invalid_material_id'], 400);
        }

        $lookup = $pdo->prepare(
            'SELECT created_by
             FROM psyspace_library_materials
             WHERE id = :id
             LIMIT 1'
        );
        $lookup->execute(['id' => (int)$id]);
        $ownerId = $lookup->fetchColumn();

        if ($ownerId === false) {
            psyspace_json(['ok' => false, 'error' => 'material_not_found'], 404);
        }
        if (!$isAdmin && (int)$ownerId !== $userId) {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }

        $delete = $pdo->prepare('DELETE FROM psyspace_library_materials WHERE id = :id');
        $delete->execute(['id' => (int)$id]);
        psyspace_json(['ok' => true, 'deleted_id' => (int)$id]);
    }

    psyspace_json(['ok' => false, 'error' => 'unknown_action'], 400);
} catch (Throwable $e) {
    error_log('[PsySpace] Library materials API failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
