<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}
function getDatabase(): PDO
{
    $configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';
    if (!is_file($configPath)) {
        throw new RuntimeException('Не найден файл конфигурации базы данных.');
    }
    $config = require $configPath;
    foreach (['host', 'database', 'username', 'password'] as $key) {
        if (!isset($config[$key]) || !is_scalar($config[$key])) {
            throw new RuntimeException('Некорректная конфигурация базы данных.');
        }
    }
    $port = isset($config['port']) ? (int)$config['port'] : 3306;
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $config['host'],
        $port,
        $config['database']
    );
    return new PDO($dsn, $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}
function getVisitorToken(): string
{
    $cookieName = 'arbr_like_visitor';
    $existing = $_COOKIE[$cookieName] ?? '';
    if (
        is_string($existing)
        && preg_match('/^[a-f0-9]{64}$/', $existing)
    ) {
        return $existing;
    }
    $token = bin2hex(random_bytes(32));
    $secure = !empty($_SERVER['HTTPS'])
        && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    setcookie($cookieName, $token, [
        'expires' => time() + 60 * 60 * 24 * 365,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    return $token;
}
function validTreeId(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    if (!preg_match(
        '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i',
        $value
    )) {
        return null;
    }
    return strtolower($value);
}
try {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        respond(405, [
            'success' => false,
            'message' => 'Метод запроса не поддерживается.',
        ]);
    }
    $db = getDatabase();
    // Cookie идентифицирует браузер, но не подтверждает личность человека.
    $visitorToken = getVisitorToken();
    if ($method === 'GET') {
        $idsRaw = $_GET['ids'] ?? '';
        if (!is_string($idsRaw) || trim($idsRaw) === '') {
            respond(200, [
                'success' => true,
                'counts' => (object)[],
                'liked_tree_ids' => [],
            ]);
        }
        $rawIds = explode(',', $idsRaw);
        if (count($rawIds) > 200) {
            respond(400, [
                'success' => false,
                'message' => 'За один запрос можно проверить не более 200 деревьев.',
            ]);
        }
        $ids = [];
        foreach ($rawIds as $rawId) {
            $id = validTreeId($rawId);
            if ($id !== null) {
                $ids[$id] = $id;
            }
        }
        if (!$ids) {
            respond(200, [
                'success' => true,
                'counts' => (object)[],
                'liked_tree_ids' => [],
            ]);
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $values = array_values($ids);
        // Возвращаем счётчики только для одобренных деревьев.
        $sql = "
            SELECT l.tree_id, COUNT(*) AS likes_count
            FROM tree_likes l
            INNER JOIN trees t ON t.id = l.tree_id
            WHERE t.status = 'approved'
              AND l.tree_id IN ($placeholders)
            GROUP BY l.tree_id
        ";
        $stmt = $db->prepare($sql);
        $stmt->execute($values);
        $counts = [];
        foreach ($stmt->fetchAll() as $row) {
            $counts[(string)$row['tree_id']] = (int)$row['likes_count'];
        }
        // Уточняем, какие из переданных деревьев лайкнул этот браузер.
        $likedSql = "
            SELECT l.tree_id
            FROM tree_likes l
            INNER JOIN trees t ON t.id = l.tree_id
            WHERE t.status = 'approved'
              AND l.visitor_token = ?
              AND l.tree_id IN ($placeholders)
        ";
        $likedStmt = $db->prepare($likedSql);
        $likedStmt->execute(array_merge([$visitorToken], $values));
        $likedIds = array_map(
            static fn(array $row): string => (string)$row['tree_id'],
            $likedStmt->fetchAll()
        );
        respond(200, [
            'success' => true,
            'counts' => (object)$counts,
            'liked_tree_ids' => $likedIds,
        ]);
    }
    $rawBody = file_get_contents('php://input');
    $body = json_decode($rawBody ?: '', true);
    if (!is_array($body)) {
        respond(400, [
            'success' => false,
            'message' => 'Некорректный JSON.',
        ]);
    }
    $treeId = validTreeId($body['tree_id'] ?? null);
    if ($treeId === null) {
        respond(400, [
            'success' => false,
            'message' => 'Некорректный идентификатор дерева.',
        ]);
    }
    $treeStmt = $db->prepare(
        "SELECT id FROM trees WHERE id = :id AND status = 'approved' LIMIT 1"
    );
    $treeStmt->execute(['id' => $treeId]);
    if (!$treeStmt->fetch()) {
        respond(404, [
            'success' => false,
            'message' => 'Опубликованное дерево не найдено.',
        ]);
    }
    // Если лайк уже есть — снимаем его. Иначе добавляем.
    // Уникальный индекс в БД не позволит создать два лайка одного браузера
    // на одно дерево при одновременных запросах.
    $checkStmt = $db->prepare(
        'SELECT 1 FROM tree_likes WHERE tree_id = ? AND visitor_token = ? LIMIT 1'
    );
    $checkStmt->execute([$treeId, $visitorToken]);
    if ($checkStmt->fetchColumn()) {
        $deleteStmt = $db->prepare(
            'DELETE FROM tree_likes WHERE tree_id = ? AND visitor_token = ?'
        );
        $deleteStmt->execute([$treeId, $visitorToken]);
        $liked = false;
    } else {
        $insertStmt = $db->prepare(
            'INSERT INTO tree_likes (tree_id, visitor_token) VALUES (?, ?)'
        );
        try {
            $insertStmt->execute([$treeId, $visitorToken]);
            $liked = true;
        } catch (PDOException $exception) {
            // Защита от повторной вставки при гонке запросов.
            if ($exception->getCode() !== '23000') {
                throw $exception;
            }
            $deleteStmt = $db->prepare(
                'DELETE FROM tree_likes WHERE tree_id = ? AND visitor_token = ?'
            );
            $deleteStmt->execute([$treeId, $visitorToken]);
            $liked = false;
        }
    }
    $countStmt = $db->prepare(
        "SELECT COUNT(*)
         FROM tree_likes l
         INNER JOIN trees t ON t.id = l.tree_id
         WHERE l.tree_id = ? AND t.status = 'approved'"
    );
    $countStmt->execute([$treeId]);
    respond(200, [
        'success' => true,
        'tree_id' => $treeId,
        'liked' => $liked,
        'count' => (int)$countStmt->fetchColumn(),
    ]);
} catch (Throwable $exception) {
    error_log('ARBR tree-likes API error: ' . $exception->getMessage());
    respond(500, [
        'success' => false,
        'message' => 'Не удалось обработать лайк. Попробуйте ещё раз.',
    ]);
}