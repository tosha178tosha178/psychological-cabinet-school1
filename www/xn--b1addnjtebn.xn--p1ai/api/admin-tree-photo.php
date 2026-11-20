
<?php

declare(strict_types=1);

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
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

const MAX_PHOTO_SIZE = 50 * 1024 * 1024;

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function removeNewFile(string $path): void
{
    if (is_file($path)) {
        @unlink($path);
    }
}

function isValidUuid(string $value): bool
{
    return (bool) preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
        $value
    );
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, [
        'success' => false,
        'message' => 'Разрешён только POST-запрос.',
    ]);
}

$now = time();

if (
    empty($_SESSION['arbr_admin_authenticated']) ||
    empty($_SESSION['arbr_admin_login_time']) ||
    empty($_SESSION['arbr_admin_last_activity']) ||
    $now - (int) $_SESSION['arbr_admin_login_time'] > 28800 ||
    $now - (int) $_SESSION['arbr_admin_last_activity'] > 1800
) {
    respond(401, [
        'success' => false,
        'message' => 'Сессия истекла. Войдите в панель администратора заново.',
    ]);
}

$expectedCsrf = $_SESSION['arbr_admin_csrf'] ?? '';
$submittedCsrf = $_POST['csrf'] ?? '';

if (
    !is_string($expectedCsrf) ||
    $expectedCsrf === '' ||
    !is_string($submittedCsrf) ||
    !hash_equals($expectedCsrf, $submittedCsrf)
) {
    respond(403, [
        'success' => false,
        'message' => 'Проверка безопасности не пройдена. Обновите страницу.',
    ]);
}

$_SESSION['arbr_admin_last_activity'] = $now;

$id = $_POST['id'] ?? '';

if (!is_string($id) || !isValidUuid($id)) {
    respond(400, [
        'success' => false,
        'message' => 'Некорректный идентификатор дерева.',
    ]);
}

if (
    !isset($_FILES['photo']) ||
    !is_array($_FILES['photo'])
) {
    respond(400, [
        'success' => false,
        'message' => 'Фотография не передана.',
    ]);
}

$file = $_FILES['photo'];

if (
    !isset($file['error'], $file['tmp_name'], $file['size']) ||
    !is_int($file['error']) ||
    !is_string($file['tmp_name']) ||
    !is_int($file['size'])
) {
    respond(400, [
        'success' => false,
        'message' => 'Некорректные данные загруженного файла.',
    ]);
}

if ($file['error'] !== UPLOAD_ERR_OK) {
    $uploadMessages = [
        UPLOAD_ERR_INI_SIZE => 'Файл превышает лимит PHP на загрузку.',
        UPLOAD_ERR_FORM_SIZE => 'Файл превышает допустимый размер.',
        UPLOAD_ERR_PARTIAL => 'Файл загрузился не полностью.',
        UPLOAD_ERR_NO_FILE => 'Выберите фотографию.',
        UPLOAD_ERR_NO_TMP_DIR => 'На сервере отсутствует временная папка.',
        UPLOAD_ERR_CANT_WRITE => 'Сервер не смог записать файл.',
        UPLOAD_ERR_EXTENSION => 'Загрузка остановлена настройками PHP.',
    ];

    respond(400, [
        'success' => false,
        'message' => $uploadMessages[$file['error']] ?? 'Ошибка загрузки файла.',
    ]);
}

if (
    $file['size'] < 1 ||
    $file['size'] > MAX_PHOTO_SIZE ||
    !is_uploaded_file($file['tmp_name'])
) {
    respond(400, [
        'success' => false,
        'message' => 'Фотография должна быть размером не более 50 МБ.',
    ]);
}

if (!class_exists('finfo')) {
    respond(500, [
        'success' => false,
        'message' => 'На сервере недоступна проверка MIME-типа файла.',
    ]);
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($file['tmp_name']);

$allowedTypes = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];

if (!is_string($mime) || !isset($allowedTypes[$mime])) {
    respond(400, [
        'success' => false,
        'message' => 'Разрешены только изображения JPG, PNG и WebP.',
    ]);
}

$imageInfo = @getimagesize($file['tmp_name']);

if (
    $imageInfo === false ||
    !isset($imageInfo['mime']) ||
    $imageInfo['mime'] !== $mime
) {
    respond(400, [
        'success' => false,
        'message' => 'Файл не прошёл проверку изображения.',
    ]);
}

/*
 * Используем тот же путь к конфигурации, что и в существующих API.
 */
$configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';

if (!is_file($configPath)) {
    respond(500, [
        'success' => false,
        'message' => 'Не найден файл конфигурации базы данных.',
    ]);
}

$config = require $configPath;

if (!is_array($config)) {
    respond(500, [
        'success' => false,
        'message' => 'Некорректная конфигурация базы данных.',
    ]);
}

$host = $config['host'] ?? '';
$database = $config['database'] ?? $config['dbname'] ?? '';
$username = $config['username'] ?? $config['user'] ?? '';
$password = $config['password'] ?? '';
$port = $config['port'] ?? null;

if (
    !is_string($host) ||
    !is_string($database) ||
    !is_string($username) ||
    !is_string($password) ||
    $host === '' ||
    $database === '' ||
    $username === ''
) {
    respond(500, [
        'success' => false,
        'message' => 'В конфигурации базы данных отсутствуют обязательные параметры.',
    ]);
}

$dsn = 'mysql:host=' . $host . ';dbname=' . $database . ';charset=utf8mb4';

if (is_int($port) || (is_string($port) && ctype_digit($port))) {
    $dsn .= ';port=' . (int) $port;
}

try {
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    error_log('ARBR admin photo DB connection failed: ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'Не удалось подключиться к базе данных.',
    ]);
}

/*
 * Фотографии хранятся в:
 * www/древокоин.рф/tree-photos/submissions/
 *
 * __DIR__ здесь указывает на папку api.
 */
$storageDir = dirname(__DIR__) . '/tree-photos/submissions';

if (!is_dir($storageDir) || !is_writable($storageDir)) {
    respond(500, [
        'success' => false,
        'message' => 'Папка tree-photos/submissions не найдена или недоступна для записи.',
    ]);
}

$extension = $allowedTypes[$mime];
$filename = gmdate('YmdHis') . '-' . bin2hex(random_bytes(16)) . '.' . $extension;
$newAbsolutePath = $storageDir . '/' . $filename;
$newRelativePath = 'submissions/' . $filename;

try {
    $pdo->beginTransaction();

    $select = $pdo->prepare(
        'SELECT id, photo_url FROM trees WHERE id = :id LIMIT 1 FOR UPDATE'
    );
    $select->execute(['id' => $id]);
    $tree = $select->fetch();

    if (!$tree) {
        $pdo->rollBack();

        respond(404, [
            'success' => false,
            'message' => 'Дерево не найдено.',
        ]);
    }

    if (!move_uploaded_file($file['tmp_name'], $newAbsolutePath)) {
        $pdo->rollBack();

        respond(500, [
            'success' => false,
            'message' => 'Не удалось сохранить фотографию на сервере.',
        ]);
    }

    $update = $pdo->prepare(
        'UPDATE trees SET photo_url = :photo_url WHERE id = :id'
    );
    $update->execute([
        'photo_url' => $newRelativePath,
        'id' => $id,
    ]);

    $pdo->commit();

    /*
     * Удаляем старый файл только после успешного обновления БД.
     * Удаление разрешено лишь для ожидаемого относительного пути
     * внутри submissions, без переходов в другие каталоги.
     */
    $oldRelativePath = $tree['photo_url'] ?? '';

    if (
        is_string($oldRelativePath) &&
        preg_match(
            '~^submissions/[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|webp)$~i',
            $oldRelativePath
        )
    ) {
        $oldFilename = substr($oldRelativePath, strlen('submissions/'));
        $oldAbsolutePath = $storageDir . '/' . $oldFilename;

        $realStorage = realpath($storageDir);
        $realOld = is_file($oldAbsolutePath) ? realpath($oldAbsolutePath) : false;

        if (
            $realStorage !== false &&
            $realOld !== false &&
            dirname($realOld) === $realStorage &&
            $realOld !== realpath($newAbsolutePath)
        ) {
            @unlink($realOld);
        }
    }

    respond(200, [
        'success' => true,
        'message' => 'Фотография успешно заменена.',
        'photo_url' => 'https://древокоин.рф/tree-photos/' . $newRelativePath,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    removeNewFile($newAbsolutePath);

    error_log('ARBR admin photo replacement failed: ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'Не удалось заменить фотографию. Проверьте журнал ошибок сервера.',
    ]);
}
