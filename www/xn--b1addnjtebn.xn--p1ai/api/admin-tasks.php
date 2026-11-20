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

function arbrAdminTasksRespond(int $status, array $data): never
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function arbrTaskNullableString(
    mixed $value,
    int $maxLength,
    string $field
): ?string {
    if ($value === null) {
        return null;
    }

    if (!is_string($value) && !is_numeric($value)) {
        throw new InvalidArgumentException(
            'Поле «' . $field . '» имеет неверный формат.'
        );
    }

    $value = trim((string) $value);

    if ($value === '') {
        return null;
    }

    if (mb_strlen($value, 'UTF-8') > $maxLength) {
        throw new InvalidArgumentException(
            'Поле «' . $field . '» слишком длинное.'
        );
    }

    return $value;
}

function arbrTaskRequiredString(
    mixed $value,
    int $maxLength,
    string $field
): string {
    $value = arbrTaskNullableString($value, $maxLength, $field);

    if ($value === null) {
        throw new InvalidArgumentException(
            'Заполни поле «' . $field . '».'
        );
    }

    return $value;
}

function arbrTaskDate(mixed $value, string $field): ?string
{
    $value = arbrTaskNullableString($value, 32, $field);

    if ($value === null) {
        return null;
    }

    $value = str_replace('T', ' ', $value);

    foreach (['!Y-m-d H:i:s', '!Y-m-d H:i'] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();

        if (
            $date !== false &&
            (
                $errors === false ||
                (
                    $errors['warning_count'] === 0 &&
                    $errors['error_count'] === 0
                )
            )
        ) {
            return $date->format('Y-m-d H:i:s');
        }
    }

    throw new InvalidArgumentException(
        'Проверь дату и время в поле «' . $field . '».'
    );
}

/**
 * Проверяет доменное имя, включая кириллические домены.
 *
 * Если доступно расширение intl, имя дополнительно проверяется
 * через IDNA/Punycode. При отсутствии intl используется проверка
 * допустимых символов и структуры доменных меток.
 */
function arbrTaskValidateHostname(string $host): bool
{
    if ($host === '' || strlen($host) > 1000) {
        return false;
    }

    // IPv6-адреса, возвращаемые parse_url в квадратных скобках.
    if (
        str_starts_with($host, '[') &&
        str_ends_with($host, ']')
    ) {
        $ip = substr($host, 1, -1);

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    // IPv4.
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        return true;
    }

    // Удаляем завершающую точку полного доменного имени.
    $hostname = rtrim($host, '.');

    if ($hostname === '' || str_contains($hostname, '..')) {
        return false;
    }

    // При наличии intl проверяем IDN по правилам UTS #46.
    if (
        function_exists('idn_to_ascii') &&
        defined('INTL_IDNA_VARIANT_UTS46')
    ) {
        $info = [];

        $asciiHost = idn_to_ascii(
            $hostname,
            IDNA_DEFAULT,
            INTL_IDNA_VARIANT_UTS46,
            $info
        );

        if (
            $asciiHost === false ||
            (
                isset($info['errors']) &&
                $info['errors'] !== 0
            )
        ) {
            return false;
        }

        $hostname = $asciiHost;
    } else {
        // Без intl разрешаем Unicode-буквы и цифры в доменных метках.
        if (!preg_match('//u', $hostname)) {
            return false;
        }
    }

    if (strlen($hostname) > 253) {
        return false;
    }

    $labels = explode('.', $hostname);

    foreach ($labels as $label) {
        if ($label === '') {
            return false;
        }

        if (strlen($label) > 63) {
            return false;
        }

        if (
            !preg_match(
                '/^[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?$/u',
                $label
            )
        ) {
            return false;
        }
    }

    return true;
}

function arbrTaskValidateUrl(?string $url): ?string
{
    if ($url === null) {
        return null;
    }

    if (strlen($url) > 500) {
        throw new InvalidArgumentException('Ссылка слишком длинная.');
    }

    // Запрещаем управляющие символы и пробелы в URL.
    if (preg_match('/[\x00-\x20\x7F]/', $url)) {
        throw new InvalidArgumentException(
            'Ссылка содержит пробелы или недопустимые символы. '
            . 'Проверь адрес и при необходимости закодируй пробелы.'
        );
    }

    // Разрешаем относительные пути только внутри текущего сайта.
    if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
        return $url;
    }

    $parts = parse_url($url);

    if ($parts === false || !is_array($parts)) {
        throw new InvalidArgumentException(
            'Не удалось разобрать ссылку. Проверь её формат.'
        );
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));

    if ($scheme !== 'https') {
        throw new InvalidArgumentException(
            'Внешние ссылки должны использовать HTTPS.'
        );
    }

    $host = $parts['host'] ?? null;

    if (!is_string($host) || $host === '') {
        throw new InvalidArgumentException(
            'В ссылке не найден домен. Укажи полный адрес, '
            . 'например https://древокоин.рф/'
        );
    }

    // Не разрешаем ссылки с логином или паролем в адресе.
    if (isset($parts['user']) || isset($parts['pass'])) {
        throw new InvalidArgumentException(
            'Ссылки с логином или паролем не разрешены.'
        );
    }

    if (!arbrTaskValidateHostname($host)) {
        throw new InvalidArgumentException(
            'Некорректное доменное имя. Проверь написание адреса.'
        );
    }

    if (isset($parts['port'])) {
        $port = $parts['port'];

        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new InvalidArgumentException(
                'Указан некорректный порт ссылки.'
            );
        }
    }

    // Сохраняем исходный URL: в том числе кириллический домен
    // и Unicode-символы пути, запроса или фрагмента.
    return $url;
}

function arbrTaskConnectDatabase(): PDO
{
    $configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';

    if (!is_file($configPath) || !is_readable($configPath)) {
        throw new RuntimeException('Database configuration unavailable.');
    }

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

    return new PDO(
        $dsn,
        (string) $config['username'],
        (string) $config['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}

function arbrTaskFind(PDO $pdo, int $id): bool
{
    $statement = $pdo->prepare(
        'SELECT id FROM arbr_tasks WHERE id = :id LIMIT 1'
    );

    $statement->execute([':id' => $id]);

    return (bool) $statement->fetch();
}

if (
    empty($_SESSION['arbr_admin_authenticated']) ||
    empty($_SESSION['arbr_admin_login_time']) ||
    empty($_SESSION['arbr_admin_last_activity']) ||
    time() - (int) $_SESSION['arbr_admin_login_time'] > 28800 ||
    time() - (int) $_SESSION['arbr_admin_last_activity'] > 1800
) {
    arbrAdminTasksRespond(401, [
        'success' => false,
        'message' => 'Сессия завершена. Войдите в панель администратора повторно.'
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    try {
        $pdo = arbrTaskConnectDatabase();

        $statement = $pdo->query("
            SELECT
                id, title, summary, description, instructions, category,
                reward_amount, reward_label, start_at, deadline_at, status,
                sort_order, button_text, button_url, published_at, completed_at,
                created_at, updated_at
            FROM arbr_tasks
            ORDER BY
                CASE status
                    WHEN 'draft' THEN 0
                    WHEN 'published' THEN 1
                    WHEN 'completed' THEN 2
                    ELSE 3
                END,
                sort_order ASC,
                updated_at DESC,
                id DESC
            LIMIT 500
        ");

        $tasks = $statement->fetchAll();

        foreach ($tasks as &$task) {
            $task['id'] = (int) $task['id'];
            $task['reward_amount'] = (int) $task['reward_amount'];
            $task['sort_order'] = (int) $task['sort_order'];
        }

        unset($task);

        $_SESSION['arbr_admin_last_activity'] = time();

        arbrAdminTasksRespond(200, [
            'success' => true,
            'count' => count($tasks),
            'tasks' => $tasks
        ]);
    } catch (Throwable $error) {
        error_log('ARBR admin tasks API error: ' . $error->getMessage());

        arbrAdminTasksRespond(500, [
            'success' => false,
            'message' => 'Не удалось загрузить задания.'
        ]);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: GET, POST');

    arbrAdminTasksRespond(405, [
        'success' => false,
        'message' => 'Метод запроса не поддерживается.'
    ]);
}

$expectedOrigin = (
    ($isHttps ? 'https://' : 'http://') .
    ($_SERVER['HTTP_HOST'] ?? '')
);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin !== '' && !hash_equals($expectedOrigin, $origin)) {
    arbrAdminTasksRespond(403, [
        'success' => false,
        'message' => 'Источник запроса не прошёл проверку безопасности.'
    ]);
}

$contentType = strtolower(
    trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])
);

if ($contentType !== 'application/json') {
    arbrAdminTasksRespond(415, [
        'success' => false,
        'message' => 'Ожидается JSON-запрос.'
    ]);
}

$rawBody = file_get_contents('php://input');

if ($rawBody === false || strlen($rawBody) > 65536) {
    arbrAdminTasksRespond(400, [
        'success' => false,
        'message' => 'Некорректный или слишком большой запрос.'
    ]);
}

$payload = json_decode($rawBody, true);

if (!is_array($payload)) {
    arbrAdminTasksRespond(400, [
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
    arbrAdminTasksRespond(403, [
        'success' => false,
        'message' => 'Проверка безопасности не пройдена. Обнови страницу.'
    ]);
}

try {
    $pdo = arbrTaskConnectDatabase();
    $action = $payload['action'] ?? '';

    if ($action === 'create' || $action === 'update') {
        $task = $payload['task'] ?? null;

        if (!is_array($task)) {
            throw new InvalidArgumentException(
                'Не найдены данные задания.'
            );
        }

        $title = arbrTaskRequiredString(
            $task['title'] ?? null,
            200,
            'Название'
        );

        $summary = arbrTaskNullableString(
            $task['summary'] ?? '',
            500,
            'Краткое описание'
        ) ?? '';

        $description = arbrTaskRequiredString(
            $task['description'] ?? null,
            60000,
            'Описание'
        );

        $instructions = arbrTaskNullableString(
            $task['instructions'] ?? null,
            60000,
            'Подробные условия'
        );

        $category = arbrTaskRequiredString(
            $task['category'] ?? 'Экология',
            100,
            'Категория'
        );

        $rewardAmountRaw = $task['reward_amount'] ?? 0;

        if (
            !(
                is_int($rewardAmountRaw) ||
                (
                    is_string($rewardAmountRaw) &&
                    ctype_digit($rewardAmountRaw)
                )
            ) ||
            (int) $rewardAmountRaw < 0 ||
            (int) $rewardAmountRaw > 2147483647
        ) {
            throw new InvalidArgumentException(
                'Вознаграждение должно быть целым числом от 0 до 2147483647.'
            );
        }

        $rewardLabel = arbrTaskRequiredString(
            $task['reward_label'] ?? 'ARBR',
            100,
            'Обозначение вознаграждения'
        );

        $startAt = arbrTaskDate(
            $task['start_at'] ?? null,
            'Начало'
        );

        $deadlineAt = arbrTaskDate(
            $task['deadline_at'] ?? null,
            'Окончание'
        );

        if (
            $startAt !== null &&
            $deadlineAt !== null &&
            $deadlineAt < $startAt
        ) {
            throw new InvalidArgumentException(
                'Окончание задания не может быть раньше его начала.'
            );
        }

        $sortOrderRaw = $task['sort_order'] ?? 100;

        if (
            !is_numeric($sortOrderRaw) ||
            (int) $sortOrderRaw < -100000 ||
            (int) $sortOrderRaw > 100000
        ) {
            throw new InvalidArgumentException(
                'Порядок отображения должен быть числом от -100000 до 100000.'
            );
        }

        $buttonText = arbrTaskRequiredString(
            $task['button_text'] ?? 'Открыть карту',
            100,
            'Текст кнопки'
        );

        $buttonUrl = arbrTaskValidateUrl(
            arbrTaskNullableString(
                $task['button_url'] ?? null,
                500,
                'Ссылка'
            )
        );

        $params = [
            ':title' => $title,
            ':summary' => $summary,
            ':description' => $description,
            ':instructions' => $instructions,
            ':category' => $category,
            ':reward_amount' => (int) $rewardAmountRaw,
            ':reward_label' => $rewardLabel,
            ':start_at' => $startAt,
            ':deadline_at' => $deadlineAt,
            ':sort_order' => (int) $sortOrderRaw,
            ':button_text' => $buttonText,
            ':button_url' => $buttonUrl,
        ];

        if ($action === 'create') {
            $statement = $pdo->prepare("
                INSERT INTO arbr_tasks (
                    title, summary, description, instructions, category,
                    reward_amount, reward_label, start_at, deadline_at, status,
                    sort_order, button_text, button_url
                ) VALUES (
                    :title, :summary, :description, :instructions, :category,
                    :reward_amount, :reward_label, :start_at, :deadline_at,
                    'draft', :sort_order, :button_text, :button_url
                )
            ");

            $statement->execute($params);

            $taskId = (int) $pdo->lastInsertId();
            $message = 'Задание создано как черновик.';
        } else {
            $taskIdRaw = $payload['id'] ?? null;

            if (
                !(
                    is_int($taskIdRaw) ||
                    (
                        is_string($taskIdRaw) &&
                        ctype_digit($taskIdRaw)
                    )
                ) ||
                (int) $taskIdRaw < 1
            ) {
                throw new InvalidArgumentException(
                    'Не указан корректный ID задания.'
                );
            }

            $taskId = (int) $taskIdRaw;
            $params[':id'] = $taskId;

            $statement = $pdo->prepare("
                UPDATE arbr_tasks
                SET
                    title = :title,
                    summary = :summary,
                    description = :description,
                    instructions = :instructions,
                    category = :category,
                    reward_amount = :reward_amount,
                    reward_label = :reward_label,
                    start_at = :start_at,
                    deadline_at = :deadline_at,
                    sort_order = :sort_order,
                    button_text = :button_text,
                    button_url = :button_url
                WHERE id = :id
            ");

            $statement->execute($params);

            if (!arbrTaskFind($pdo, $taskId)) {
                throw new RuntimeException('Задание не найдено.');
            }

            $message = 'Изменения задания сохранены.';
        }
    } elseif ($action === 'set_status') {
        $taskIdRaw = $payload['id'] ?? null;
        $status = $payload['status'] ?? '';

        if (
            !(
                is_int($taskIdRaw) ||
                (
                    is_string($taskIdRaw) &&
                    ctype_digit($taskIdRaw)
                )
            ) ||
            (int) $taskIdRaw < 1
        ) {
            throw new InvalidArgumentException(
                'Не указан корректный ID задания.'
            );
        }

        if (
            !in_array(
                $status,
                ['draft', 'published', 'completed', 'archived'],
                true
            )
        ) {
            throw new InvalidArgumentException(
                'Недопустимый статус задания.'
            );
        }

        $taskId = (int) $taskIdRaw;

        if ($status === 'published') {
            $statement = $pdo->prepare("
                UPDATE arbr_tasks
                SET
                    status = 'published',
                    published_at = COALESCE(published_at, NOW()),
                    completed_at = NULL
                WHERE id = :id
            ");

            $statement->execute([':id' => $taskId]);
        } elseif ($status === 'completed') {
            $statement = $pdo->prepare("
                UPDATE arbr_tasks
                SET
                    status = 'completed',
                    completed_at = NOW()
                WHERE id = :id
            ");

            $statement->execute([':id' => $taskId]);
        } else {
            $statement = $pdo->prepare("
                UPDATE arbr_tasks
                SET
                    status = :status,
                    completed_at = NULL
                WHERE id = :id
            ");

            $statement->execute([
                ':status' => $status,
                ':id' => $taskId,
            ]);
        }

        if (!arbrTaskFind($pdo, $taskId)) {
            throw new RuntimeException('Задание не найдено.');
        }

        $message = match ($status) {
            'draft' => 'Задание переведено в черновики.',
            'published' => 'Задание опубликовано.',
            'completed' => 'Задание отмечено завершённым.',
            'archived' => 'Задание архивировано.',
        };
    } else {
        throw new InvalidArgumentException('Неизвестная команда.');
    }

    $_SESSION['arbr_admin_last_activity'] = time();

    arbrAdminTasksRespond(200, [
        'success' => true,
        'id' => $taskId,
        'message' => $message
    ]);
} catch (InvalidArgumentException $error) {
    arbrAdminTasksRespond(400, [
        'success' => false,
        'message' => $error->getMessage()
    ]);
} catch (Throwable $error) {
    error_log('ARBR admin tasks API error: ' . $error->getMessage());

    arbrAdminTasksRespond(500, [
        'success' => false,
        'message' => 'Не удалось выполнить действие с заданием.'
    ]);
}
