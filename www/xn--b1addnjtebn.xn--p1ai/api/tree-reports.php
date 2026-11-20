<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function publicReportsRespond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    publicReportsRespond(405, ['success' => false, 'error' => 'method_not_allowed', 'message' => 'Используйте GET.']);
}
$treeId = trim((string)($_GET['tree_id'] ?? ''));
if ($treeId === '' || mb_strlen($treeId, 'UTF-8') > 255) {
    publicReportsRespond(400, ['success' => false, 'error' => 'invalid_tree_id', 'message' => 'Не удалось определить дерево.']);
}
$configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    error_log('ARBR public tree reports API: database configuration unavailable.');
    publicReportsRespond(500, ['success' => false, 'error' => 'server_configuration_error', 'message' => 'Сервис временно недоступен.']);
}
try {
    $config = require $configPath;
    if (!is_array($config)) throw new RuntimeException('Invalid database configuration.');
    foreach (['host', 'database', 'username', 'password'] as $key) {
        if (!array_key_exists($key, $config)) throw new RuntimeException('Missing database configuration key.');
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string)$config['host'], (int)($config['port'] ?? 3306), (string)$config['database']);
    $pdo = new PDO($dsn, (string)$config['username'], (string)$config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $tree = $pdo->prepare("SELECT id FROM trees WHERE id = :id AND status = 'approved' LIMIT 1");
    $tree->execute(['id' => $treeId]);
    if (!$tree->fetch()) publicReportsRespond(404, ['success' => false, 'error' => 'tree_not_found', 'message' => 'Опубликованное дерево не найдено.']);

    $statement = $pdo->prepare("SELECT id, category, message, photo_url, created_at FROM tree_reports WHERE tree_id = :tree_id AND status = 'approved' ORDER BY reviewed_at DESC, created_at DESC LIMIT 100");
    $statement->execute(['tree_id' => $treeId]);
    $reports = $statement->fetchAll();
    $labels = ['disease' => 'Болезнь или грибок', 'pests' => 'Вредители', 'trunk_damage' => 'Повреждение ствола или ветвей', 'dangerous' => 'Возможная опасность для людей', 'drying' => 'Дерево засыхает', 'other' => 'Другая проблема'];
    foreach ($reports as &$report) {
        $report['category_label'] = $labels[(string)$report['category']] ?? 'Другая проблема';
        $photo = trim((string)($report['photo_url'] ?? ''));
        if ($photo === '') $report['photo_url'] = null;
        elseif (preg_match('~^https?://~i', $photo) === 1) $report['photo_url'] = $photo;
        else $report['photo_url'] = '/tree-photos/' . ltrim(str_replace('\\', '/', $photo), '/');
    }
    unset($report);
    publicReportsRespond(200, ['success' => true, 'count' => count($reports), 'reports' => $reports]);
} catch (Throwable $error) {
    error_log('ARBR public tree reports API error: ' . $error->getMessage());
    publicReportsRespond(500, ['success' => false, 'error' => 'server_error', 'message' => 'Не удалось загрузить подтверждённые сообщения.']);
}
