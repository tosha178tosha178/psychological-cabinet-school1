<?php
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Strict',
    'path' => '/',
]);

session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function respond(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function cleanNullable($value): ?string
{
    if ($value === null) {
        return null;
    }

    $value = trim((string) $value);

    if ($value === '' || strtolower($value) === 'null') {
        return null;
    }

    return $value;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    respond(405, [
        'success' => false,
        'message' => 'Метод не поддерживается.'
    ]);
}

if (
    empty($_SESSION['arbr_admin_authenticated']) ||
    empty($_SESSION['arbr_admin_login_time']) ||
    empty($_SESSION['arbr_admin_last_activity']) ||
    time() - (int) $_SESSION['arbr_admin_login_time'] > 28800 ||
    time() - (int) $_SESSION['arbr_admin_last_activity'] > 1800
) {
    respond(401, [
        'success' => false,
        'message' => 'Требуется вход администратора.'
    ]);
}

$_SESSION['arbr_admin_last_activity'] = time();

$configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';

if (!is_file($configPath)) {
    error_log('ARBR admin API: database config file not found.');
    respond(500, [
        'success' => false,
        'message' => 'Ошибка конфигурации базы данных.'
    ]);
}

$config = require $configPath;

if (!is_array($config)) {
    error_log('ARBR admin API: database config has invalid format.');
    respond(500, [
        'success' => false,
        'message' => 'Ошибка конфигурации базы данных.'
    ]);
}

try {
    $host = $config['host'] ?? '127.0.0.1';
    $port = (int) ($config['port'] ?? 3306);
    $dbname = $config['dbname'] ?? $config['database'] ?? null;
    $username = $config['username'] ?? $config['user'] ?? null;
    $password = $config['password'] ?? null;

    if (
        !is_string($dbname) || $dbname === '' ||
        !is_string($username) || $username === '' ||
        !is_string($password)
    ) {
        throw new RuntimeException('Invalid database configuration.');
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $host,
        $port,
        $dbname
    );

    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $stmt = $pdo->query(
        "SELECT
            t.id,
            t.title,
            t.description,
            t.latitude,
            t.longitude,
            t.photo_url,
            t.status,
            t.created_at,
            t.reviewed_at,
            t.rejection_reason,
            t.tree_type,
            s.username AS submitter_username,
            s.telegram_handle AS submitter_telegram,
            s.contact AS submitter_contact
         FROM trees AS t
         LEFT JOIN arbr_submitters AS s
            ON s.id = t.submitter_id
         ORDER BY
            CASE WHEN t.status = 'pending' THEN 0 ELSE 1 END,
            t.created_at DESC
         LIMIT 500"
    );

    $trees = $stmt->fetchAll();

    foreach ($trees as &$tree) {
        $tree['latitude'] = (float) $tree['latitude'];
        $tree['longitude'] = (float) $tree['longitude'];

        $tree['photo_url'] = cleanNullable($tree['photo_url']);

        if ($tree['photo_url'] !== null) {
            $tree['photo_url'] =
                'https://древокоин.рф/tree-photos/' .
                ltrim($tree['photo_url'], '/');
        }

        $tree['rejection_reason'] = cleanNullable($tree['rejection_reason']);
        $tree['tree_type'] = cleanNullable($tree['tree_type']);
        $tree['submitter_username'] = cleanNullable($tree['submitter_username']);
        $tree['submitter_telegram'] = cleanNullable($tree['submitter_telegram']);
        $tree['submitter_contact'] = cleanNullable($tree['submitter_contact']);
    }
    unset($tree);

    respond(200, [
        'success' => true,
        'count' => count($trees),
        'trees' => $trees
    ]);
} catch (Throwable $e) {
    error_log('ARBR admin API database error: ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'Не удалось загрузить список деревьев.'
    ]);
}

