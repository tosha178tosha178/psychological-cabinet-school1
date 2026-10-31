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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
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
        'message' => 'Сессия истекла. Войдите повторно.'
    ]);
}

$csrf = $_SESSION['arbr_admin_csrf'] ?? '';
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';

if (stripos($contentType, 'application/json') === false) {
    respond(415, [
        'success' => false,
        'message' => 'Ожидался JSON-запрос.'
    ]);
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data)) {
    respond(400, [
        'success' => false,
        'message' => 'Некорректные данные запроса.'
    ]);
}

$providedCsrf = $data['csrf'] ?? '';

if (
    !is_string($csrf) ||
    $csrf === '' ||
    !is_string($providedCsrf) ||
    !hash_equals($csrf, $providedCsrf)
) {
    respond(403, [
        'success' => false,
        'message' => 'Проверка безопасности не пройдена. Обновите страницу.'
    ]);
}

$_SESSION['arbr_admin_last_activity'] = time();

$id = $data['id'] ?? '';

if (!is_string($id) || !preg_match(
    '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
    $id
)) {
    respond(400, [
        'success' => false,
        'message' => 'Некорректный идентификатор записи.'
    ]);
}

$action = $data['action'] ?? '';

if (!is_string($action)) {
    respond(400, [
        'success' => false,
        'message' => 'Не указано действие.'
    ]);
}

$configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';

if (!is_file($configPath)) {
    error_log('ARBR admin action: database config file not found.');
    respond(500, [
        'success' => false,
        'message' => 'Ошибка конфигурации базы данных.'
    ]);
}

$config = require $configPath;

if (!is_array($config)) {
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

    $check = $pdo->prepare('SELECT id, status FROM trees WHERE id = ? LIMIT 1');
    $check->execute([$id]);
    $tree = $check->fetch();

    if (!$tree) {
        respond(404, [
            'success' => false,
            'message' => 'Запись не найдена.'
        ]);
    }

    if ($action === 'approve') {
        $stmt = $pdo->prepare(
            "UPDATE trees
             SET status = 'approved',
                 reviewed_at = NOW(),
                 rejection_reason = NULL
             WHERE id = ?"
        );
        $stmt->execute([$id]);

        respond(200, [
            'success' => true,
            'message' => 'Дерево одобрено и опубликовано.'
        ]);
    }

    if ($action === 'reject') {
        $reason = $data['reason'] ?? '';

        if (!is_string($reason)) {
            respond(400, [
                'success' => false,
                'message' => 'Некорректная причина отклонения.'
            ]);
        }

        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason, 'UTF-8') > 2000) {
            respond(400, [
                'success' => false,
                'message' => 'Причина отклонения обязательна и должна быть не длиннее 2000 символов.'
            ]);
        }

        $stmt = $pdo->prepare(
            "UPDATE trees
             SET status = 'rejected',
                 reviewed_at = NOW(),
                 rejection_reason = ?
             WHERE id = ?"
        );
        $stmt->execute([$reason, $id]);

        respond(200, [
            'success' => true,
            'message' => 'Заявка отклонена. Причина сохранена.'
        ]);
    }

    if ($action === 'update') {
        $title = $data['title'] ?? null;
        $treeType = $data['tree_type'] ?? null;
        $description = $data['description'] ?? '';
        $latitude = $data['latitude'] ?? null;
        $longitude = $data['longitude'] ?? null;

        if (
            !is_string($title) ||
            !is_string($treeType) ||
            !is_string($description)
        ) {
            respond(400, [
                'success' => false,
                'message' => 'Проверьте текстовые поля.'
            ]);
        }

        $title = trim($title);
        $treeType = trim($treeType);
        $description = trim($description);

        if ($title === '' || mb_strlen($title, 'UTF-8') > 255) {
            respond(400, [
                'success' => false,
                'message' => 'Название обязательно и должно быть не длиннее 255 символов.'
            ]);
        }

        if ($treeType === '' || mb_strlen($treeType, 'UTF-8') > 255) {
            respond(400, [
                'success' => false,
                'message' => 'Укажите вид дерева длиной не более 255 символов.'
            ]);
        }

        if (mb_strlen($description, 'UTF-8') > 10000) {
            respond(400, [
                'success' => false,
                'message' => 'Описание слишком длинное.'
            ]);
        }

        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            respond(400, [
                'success' => false,
                'message' => 'Координаты должны быть числами.'
            ]);
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if (
            !is_finite($latitude) ||
            !is_finite($longitude) ||
            $latitude < -90 ||
            $latitude > 90 ||
            $longitude < -180 ||
            $longitude > 180
        ) {
            respond(400, [
                'success' => false,
                'message' => 'Координаты выходят за допустимые пределы.'
            ]);
        }

        $stmt = $pdo->prepare(
            'UPDATE trees
             SET title = ?,
                 tree_type = ?,
                 description = ?,
                 latitude = ?,
                 longitude = ?
             WHERE id = ?'
        );

        $stmt->execute([
            $title,
            $treeType,
            $description,
            $latitude,
            $longitude,
            $id
        ]);

        respond(200, [
            'success' => true,
            'message' => 'Изменения сохранены.'
        ]);
    }

    respond(400, [
        'success' => false,
        'message' => 'Неизвестное действие.'
    ]);
} catch (Throwable $e) {
    error_log('ARBR admin action error: ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'Не удалось выполнить операцию. Проверьте журнал ошибок сервера.'
    ]);
}