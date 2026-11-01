<?php
declare(strict_types=1);

/*
 * ARBR AI — отдельный директорский endpoint первого запуска.
 * Только аналитический запрос; без записи в БД и без бизнес-действий.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

function arbrAiResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

try {
    require_once __DIR__ . '/config.php';
    arbr_start_session();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        header('Allow: POST');
        arbrAiResponse(['ok' => false, 'error' => 'Поддерживается только POST.'], 405);
    }

    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 100000) {
        arbrAiResponse(['ok' => false, 'error' => 'Запрос слишком большой.'], 413);
    }

    $rawInput = file_get_contents('php://input');
    $input = is_string($rawInput) && $rawInput !== ''
        ? json_decode($rawInput, true)
        : null;

    if (!is_array($input)) {
        arbrAiResponse(['ok' => false, 'error' => 'Передан некорректный JSON.'], 400);
    }

    if ((string) ($input['action'] ?? '') !== 'analyze') {
        arbrAiResponse(['ok' => false, 'error' => 'Неизвестное действие.'], 400);
    }

    $db = arbr_db();

    if (empty($_SESSION['user_id'])) {
        arbrAiResponse(['ok' => false, 'error' => 'Необходима авторизация.'], 401);
    }

    $userStmt = $db->prepare(
        'SELECT u.id, u.role, u.status, a.admin_role
         FROM arbr_users u
         LEFT JOIN arbr_admins a ON a.user_id = u.id
         WHERE u.id = :id
         LIMIT 1'
    );
    $userStmt->execute([':id' => (int) $_SESSION['user_id']]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || (string) $user['status'] !== 'active') {
        arbrAiResponse(['ok' => false, 'error' => 'Учётная запись неактивна.'], 403);
    }

    $isDirector = strtolower((string) ($user['role'] ?? '')) === 'director'
        || strtolower((string) ($user['admin_role'] ?? '')) === 'director';

    if (!$isDirector) {
        arbrAiResponse(['ok' => false, 'error' => 'ARBR AI первого запуска доступен только директору.'], 403);
    }

    $providedCsrf = (string) (
        $input['csrf']
        ?? $_SERVER['HTTP_X_CSRF_TOKEN']
        ?? ''
    );
    $expectedCsrf = (string) ($_SESSION['csrf_token'] ?? '');

    if (
        $providedCsrf === ''
        || $expectedCsrf === ''
        || !hash_equals($expectedCsrf, $providedCsrf)
    ) {
        arbrAiResponse(['ok' => false, 'error' => 'Проверка безопасности не пройдена. Обновите страницу.'], 403);
    }

    $lastRequestAt = (int) ($_SESSION['arbr_ai_last_request_at'] ?? 0);
    if ($lastRequestAt > 0 && time() - $lastRequestAt < 10) {
        arbrAiResponse(['ok' => false, 'error' => 'Подождите несколько секунд перед следующим анализом.'], 429);
    }

    if (
        (isset($input['topic']) && !is_string($input['topic']))
        || !isset($input['report'])
        || !is_string($input['report'])
    ) {
        arbrAiResponse(['ok' => false, 'error' => 'Тема и материалы должны быть обычным текстом.'], 400);
    }

    $topic = trim($input['topic'] ?? '');
    $report = trim($input['report']);

    if (function_exists('mb_strlen')) {
        $reportLength = mb_strlen($report, 'UTF-8');
    } else {
        $reportLength = strlen($report);
    }

    if ($report === '') {
        arbrAiResponse(['ok' => false, 'error' => 'Вставьте отчёт или материалы для анализа.'], 400);
    }

    if ($reportLength > 30000) {
        arbrAiResponse(['ok' => false, 'error' => 'Материалы превышают лимит 30 000 символов.'], 413);
    }

    if (function_exists('mb_substr')) {
        $topic = mb_substr($topic, 0, 300, 'UTF-8');
    } else {
        $topic = substr($topic, 0, 300);
    }

    /*
     * Секрет провайдера хранится вне публичного каталога www.
     * Endpoint не принимает ключ, URL или модель от клиента.
     */
    $privateConfig = dirname(__DIR__, 3) . '/arbr-private/gigachat-config.php';

    if (!is_file($privateConfig)) {
        arbrAiResponse(['ok' => false, 'error' => 'Не найдена серверная конфигурация AI-провайдера.'], 503);
    }

    require_once $privateConfig;

    if (
        !function_exists('arbr_gigachat_is_configured')
        || !arbr_gigachat_is_configured()
    ) {
        arbrAiResponse(['ok' => false, 'error' => 'AI-провайдер ещё не настроен.'], 503);
    }

    require_once __DIR__ . '/ai/AIProvider.php';
    require_once __DIR__ . '/ai/providers/CloudRuProvider.php';
    require_once __DIR__ . '/ai/AIAnalyst.php';

    $_SESSION['arbr_ai_last_request_at'] = time();
    session_write_close();

    $analyst = new ARBR\\AI\\AIAnalyst();
    $result = $analyst->analyze($topic, $report);

    arbrAiResponse([
        'ok' => true,
        'analysis' => $result['text'],
        'model' => $result['model'],
        'usage' => $result['usage'],
        'instruction_version' => '1.0',
        'created_at' => gmdate('c'),
        'stored' => false,
    ]);
} catch (Throwable $error) {
    /*
     * Не возвращаем клиенту пути, SQL, содержимое конфигурации,
     * API-ключи или внутренние сообщения низкоуровневых библиотек.
     */
    $safeMessage = $error instanceof RuntimeException
        ? $error->getMessage()
        : 'Внутренняя ошибка ARBR AI. Проверьте серверный журнал.';

    arbrAiResponse([
        'ok' => false,
        'error' => $safeMessage,
    ], 500);
}
