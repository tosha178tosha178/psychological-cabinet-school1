<?php
declare(strict_types=1);

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

function readMaintenanceState(string $path): array
{
    if (!is_file($path)) {
        return [
            'enabled' => false,
            'message' => 'На сайте проводятся технические работы. Попробуйте зайти немного позже.',
            'updated_at' => null
        ];
    }

    $contents = file_get_contents($path);

    if ($contents === false) {
        throw new RuntimeException('Не удалось прочитать состояние технических работ.');
    }

    $state = json_decode($contents, true);

    if (
        !is_array($state) ||
        !isset($state['enabled']) ||
        !is_bool($state['enabled'])
    ) {
        throw new RuntimeException('Файл состояния технических работ имеет неверный формат.');
    }

    $message = $state['message'] ?? 'На сайте проводятся технические работы. Попробуйте зайти немного позже.';

    if (!is_string($message)) {
        $message = 'На сайте проводятся технические работы. Попробуйте зайти немного позже.';
    }

    return [
        'enabled' => $state['enabled'],
        'message' => $message,
        'updated_at' => isset($state['updated_at']) && is_string($state['updated_at'])
            ? $state['updated_at']
            : null
    ];
}

function saveMaintenanceState(string $path, array $state): void
{
    $directory = dirname($path);

    if (!is_dir($directory) || !is_writable($directory)) {
        throw new RuntimeException('Каталог arbr-private не существует или недоступен для записи.');
    }

    $json = json_encode(
        $state,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_PRETTY_PRINT
    );

    if ($json === false) {
        throw new RuntimeException('Не удалось подготовить состояние для сохранения.');
    }

    $temporaryPath = $path . '.tmp-' . bin2hex(random_bytes(8));

    if (file_put_contents($temporaryPath, $json . PHP_EOL, LOCK_EX) === false) {
        throw new RuntimeException('Не удалось записать временный файл состояния.');
    }

    @chmod($temporaryPath, 0600);

    if (!rename($temporaryPath, $path)) {
        @unlink($temporaryPath);
        throw new RuntimeException('Не удалось сохранить состояние технических работ.');
    }

    @chmod($path, 0600);
}

$privateDirectory = dirname(__DIR__, 3) . '/arbr-private';
$statePath = $privateDirectory . '/maintenance-state.json';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $state = readMaintenanceState($statePath);

        respond(200, [
            'success' => true,
            'enabled' => $state['enabled'],
            'message' => $state['message'],
            'updated_at' => $state['updated_at']
        ]);
    } catch (Throwable $error) {
        error_log('[ARBR maintenance] ' . $error->getMessage());

        // Если состояние нельзя прочитать, публичный баннер не включаем.
        respond(200, [
            'success' => true,
            'enabled' => false,
            'message' => '',
            'updated_at' => null
        ]);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: GET, POST');
    respond(405, [
        'success' => false,
        'message' => 'Метод запроса не поддерживается.'
    ]);
}

$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

session_set_cookie_params([
    'httponly' => true,
    'secure' => $isHttps,
    'samesite' => 'Strict',
    'path' => '/',
]);

session_start();

if (
    empty($_SESSION['arbr_admin_authenticated']) ||
    empty($_SESSION['arbr_admin_login_time']) ||
    empty($_SESSION['arbr_admin_last_activity']) ||
    time() - (int) $_SESSION['arbr_admin_login_time'] > 28800 ||
    time() - (int) $_SESSION['arbr_admin_last_activity'] > 1800
) {
    respond(401, [
        'success' => false,
        'message' => 'Сессия завершена. Войдите в панель администратора повторно.'
    ]);
}

$expectedOrigin = (
    ($isHttps ? 'https://' : 'http://') .
    ($_SERVER['HTTP_HOST'] ?? '')
);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin !== '' && !hash_equals($expectedOrigin, $origin)) {
    respond(403, [
        'success' => false,
        'message' => 'Источник запроса не прошёл проверку безопасности.'
    ]);
}

$contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));

if ($contentType !== 'application/json') {
    respond(415, [
        'success' => false,
        'message' => 'Ожидается JSON-запрос.'
    ]);
}

$rawBody = file_get_contents('php://input');

if ($rawBody === false || strlen($rawBody) > 8192) {
    respond(400, [
        'success' => false,
        'message' => 'Некорректный или слишком большой запрос.'
    ]);
}

$payload = json_decode($rawBody, true);

if (!is_array($payload)) {
    respond(400, [
        'success' => false,
        'message' => 'Не удалось прочитать данные запроса.'
    ]);
}

$submittedCsrf = $payload['csrf'] ?? '';
$expectedCsrf = $_SESSION['arbr_admin_csrf'] ?? '';

if (
    !is_string($submittedCsrf) ||
    !is_string($expectedCsrf) ||
    $expectedCsrf === '' ||
    !hash_equals($expectedCsrf, $submittedCsrf)
) {
    respond(403, [
        'success' => false,
        'message' => 'Проверка безопасности не пройдена. Обновите страницу.'
    ]);
}

$action = $payload['action'] ?? null;

if (!in_array($action, ['enable', 'disable'], true)) {
    respond(400, [
        'success' => false,
        'message' => 'Неизвестная команда.'
    ]);
}

$message = 'На сайте проводятся технические работы. Попробуйте зайти немного позже.';

try {
    $state = [
        'enabled' => $action === 'enable',
        'message' => $message,
        'updated_at' => gmdate('c')
    ];

    saveMaintenanceState($statePath, $state);

    $_SESSION['arbr_admin_last_activity'] = time();

    respond(200, [
        'success' => true,
        'enabled' => $state['enabled'],
        'message' => $state['enabled']
            ? 'Технические работы включены.'
            : 'Технические работы отключены.',
        'updated_at' => $state['updated_at']
    ]);
} catch (Throwable $error) {
    error_log('[ARBR maintenance] ' . $error->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'Не удалось сохранить состояние. Проверьте права доступа к каталогу arbr-private.'
    ]);
}
