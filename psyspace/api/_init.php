<?php
declare(strict_types=1);

/**
 * Общая инициализация защищённых API PsySpace.
 * Не выводит технические ошибки клиенту.
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');

function psyspace_json(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function psyspace_require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
}

function psyspace_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (empty($_SERVER['HTTPS']) || strtolower((string)$_SERVER['HTTPS']) === 'off') {
        psyspace_json(['ok' => false, 'error' => 'https_required'],  400);
    }

    // Keep the login across browser restarts and renew it on authenticated requests.
    // The session remains valid for up to one year unless the user explicitly logs out.
    $sessionLifetime = 31536000;
    session_name('PSYSPACESESSID');
    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    ini_set('session.cookie_lifetime', (string)$sessionLifetime);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path' => '/psyspace/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();

    // Sliding expiration: refresh the persistent cookie whenever the session is used.
    setcookie(session_name(), session_id(), [
        'expires' => time() + $sessionLifetime,
        'path' => '/psyspace/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function psyspace_read_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_json'], 400);
    }
    return $data;
}

function psyspace_check_same_origin(): void
{
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        return;
    }

    $allowedHosts = [
        'xn--b1addnjtebn.xn--p1ai',
        'древокоин.рф',
        'psysbor1.ru',
        'www.psysbor1.ru',
    ];

    $requestHost = strtolower(rtrim((string)($_SERVER['HTTP_HOST'] ?? ''), '.'));
    $requestHost = (string)preg_replace('/:\\d+$/', '', $requestHost);
    $requestHostAllowed = in_array($requestHost, $allowedHosts, true);

    $https = isset($_SERVER['HTTPS'])
        && $_SERVER['HTTPS'] !== ''
        && strtolower((string)$_SERVER['HTTPS']) !== 'off';

    if (!$https || !$requestHostAllowed) {
        psyspace_json(['ok' => false, 'error' => 'origin_not_allowed'], 403);
    }

    // Some browser privacy contexts send the opaque Origin value "null".
    // Accept it only when Fetch Metadata confirms a same-origin request
    // and the request host is the explicitly allowed PsySpace domain.
    if (strtolower($origin) === 'null') {
        $fetchSite = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        if ($fetchSite !== 'same-origin') {
            psyspace_json(['ok' => false, 'error' => 'origin_not_allowed'], 403);
        }
        return;
    }

    $parts = parse_url($origin);
    $originScheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
    $originHost = is_array($parts) ? strtolower(rtrim((string)($parts['host'] ?? ''), '.')) : '';
    $originPort = is_array($parts) ? ($parts['port'] ?? null) : null;

    if (
        $originScheme !== 'https'
        || !in_array($originHost, $allowedHosts, true)
        || ($originPort !== null && $originPort !== 443)
    ) {
        psyspace_json(['ok' => false, 'error' => 'origin_not_allowed'], 403);
    }
}

function psyspace_require_auth(PDO $pdo): array
{
    psyspace_start_session();

    $userId = $_SESSION['psyspace_user_id'] ?? null;

    if (!is_int($userId) && !(is_string($userId) && ctype_digit($userId))) {
        psyspace_json(['ok' => false, 'error' => 'unauthorized'], 401);
    }

    $stmt = $pdo->prepare(
        'SELECT id, login, full_name, role, is_active
         FROM users
         WHERE id = :id
         LIMIT 1'
    );
    $stmt->execute(['id' => (int)$userId]);
    $user = $stmt->fetch();

    if (!$user || (int)$user['is_active'] !== 1) {
        $_SESSION = [];
        session_destroy();
        psyspace_json(['ok' => false, 'error' => 'account_unavailable'], 401);
    }

    $_SESSION['psyspace_last_activity'] = time();
    return $user;
}

function psyspace_require_csrf_header(): void
{
    // Для API, которые уже прочитали JSON-тело запроса, CSRF проверяется
    // исключительно по заголовку, чтобы не читать php://input повторно.
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $known = $_SESSION['psyspace_csrf'] ?? '';

    if (
        !is_string($provided)
        || !is_string($known)
        || $known === ''
        || !hash_equals($known, $provided)
    ) {
        psyspace_json(['ok' => false, 'error' => 'csrf_failed'], 403);
    }
}

function psyspace_require_csrf(): void
{
    $input = psyspace_read_json();
    $provided = $input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $known = $_SESSION['psyspace_csrf'] ?? '';

    if (!is_string($provided) || !is_string($known) || $known === '' || !hash_equals($known, $provided)) {
        psyspace_json(['ok' => false, 'error' => 'csrf_failed'], 403);
    }
}

require_once __DIR__ . '/db.php';
