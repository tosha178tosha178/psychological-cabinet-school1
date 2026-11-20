<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function treesRespond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    treesRespond(405, ['success' => false, 'error' => 'method_not_allowed', 'message' => 'Используйте GET.']);
}

$configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    error_log('ARBR trees API: database configuration unavailable.');
    treesRespond(500, ['success' => false, 'error' => 'server_configuration_error', 'message' => 'Сервис временно недоступен.']);
}

try {
    $config = require $configPath;
    if (!is_array($config)) {
        throw new RuntimeException('Invalid database configuration.');
    }
    foreach (['host', 'database', 'username', 'password'] as $key) {
        if (!array_key_exists($key, $config)) {
            throw new RuntimeException('Missing database configuration key.');
        }
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        (string) $config['host'],
        (int) ($config['port'] ?? 3306),
        (string) $config['database']
    );
    $pdo = new PDO($dsn, (string) $config['username'], (string) $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $statement = $pdo->query("
        SELECT
            t.id,
            t.title,
            t.description,
            t.latitude,
            t.longitude,
            t.photo_url,
            t.status,
            t.created_at,
            t.tree_type,
            EXISTS (
                SELECT 1
                FROM tree_reports tr
                WHERE tr.tree_id = t.id
            ) AS has_report,
            (
                SELECT COUNT(*)
                FROM tree_reports tr_count
                WHERE tr_count.tree_id = t.id
            ) AS report_count
        FROM trees t
        WHERE t.status = 'approved'
        ORDER BY t.created_at DESC
    ");
    $trees = $statement->fetchAll();

    foreach ($trees as &$tree) {
        $tree['latitude'] = $tree['latitude'] !== null ? (float) $tree['latitude'] : null;
        $tree['longitude'] = $tree['longitude'] !== null ? (float) $tree['longitude'] : null;
        $tree['has_report'] = (bool) ((int) ($tree['has_report'] ?? 0));
        $tree['report_count'] = (int) ($tree['report_count'] ?? 0);

        $photo = trim((string) ($tree['photo_url'] ?? ''));
        if ($photo === '') {
            $tree['photo_url'] = null;
        } elseif (preg_match('~^https?://~i', $photo) === 1) {
            $tree['photo_url'] = $photo;
        } else {
            $photo = ltrim(str_replace('\\', '/', $photo), '/');
            $tree['photo_url'] = '/tree-photos/' . $photo;
        }
    }
    unset($tree);

    treesRespond(200, ['success' => true, 'count' => count($trees), 'trees' => $trees]);
} catch (Throwable $error) {
    error_log('ARBR trees API error: ' . $error->getMessage());
    treesRespond(500, ['success' => false, 'error' => 'server_error', 'message' => 'Не удалось загрузить деревья.']);
}
