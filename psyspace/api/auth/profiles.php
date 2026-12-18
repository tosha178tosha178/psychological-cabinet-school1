<?php
declare(strict_types=1);

require_once __DIR__ . '/../_init.php';

// Browser-local, server-side grants: never store passwords, PINs or auth tokens in JS.
// The normal application still authorizes only psyspace_user_id.
const PROFILE_ROLES = ['admin', 'psychologist'];
const PROFILE_LIMIT = 8;
const PROFILE_TTL = 2592000; // 30 days for a dormant grant.

function profiles_error(string $error, int $status = 400): never
{
    psyspace_json(['ok' => false, 'error' => $error], $status);
}

function profiles_user(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, login, full_name, role, is_active, password_hash FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $user = $stmt->fetch();
    return $user && (int)$user['is_active'] === 1 && in_array($user['role'], PROFILE_ROLES, true) ? $user : null;
}

function profiles_available(PDO $pdo): void
{
    // Existing installations can initialize the two isolated tables without changing users.
    try {
        $pdo->query('SELECT user_id FROM profile_switch_pins LIMIT 0');
        $pdo->query('SELECT bucket FROM profile_switch_attempts LIMIT 0');
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        $pdo->exec('CREATE TABLE IF NOT EXISTS profile_switch_pins (user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, pin_hash VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS profile_switch_attempts (bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY, attempts INT UNSIGNED NOT NULL DEFAULT 0, expires_at BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }
}

function profiles_pepper(): string
{
    static $secret = null;
    if ($secret !== null) return $secret;
    $config = require __DIR__ . '/../config.php';
    // Optional stable independent secret; otherwise use the existing server-only DB secret.
    $key = $config['profile_pin_pepper'] ?? $config['db']['password'] ?? '';
    if (!is_string($key) || $key === '') throw new RuntimeException('Missing profile PIN secret');
    return $secret = hash_hmac('sha256', 'psyspace/profile-pin/v1', $key, true);
}

function profiles_pin_material(string $pin, int $id): string
{
    return hash_hmac('sha256', $id . ':' . $pin, profiles_pepper());
}

function profiles_pin(string $key, array $input): string
{
    $pin = $input[$key] ?? null;
    if (!is_string($pin) || !preg_match('/\A[0-9]{4}\z/', $pin)) profiles_error('invalid_pin_format');
    return $pin;
}

function profiles_pin_hash(PDO $pdo, int $id): ?string
{
    $stmt = $pdo->prepare('SELECT pin_hash FROM profile_switch_pins WHERE user_id = ?');
    $stmt->execute([$id]);
    $hash = $stmt->fetchColumn();
    return is_string($hash) && $hash !== '' ? $hash : null;
}

function profiles_save_pin(PDO $pdo, int $id, string $pin, bool $createOnly = false): void
{
    $hash = password_hash(profiles_pin_material($pin, $id), PASSWORD_DEFAULT);
    $sql = $createOnly
        ? 'INSERT IGNORE INTO profile_switch_pins (user_id, pin_hash) VALUES (?, ?)'
        : 'INSERT INTO profile_switch_pins (user_id, pin_hash) VALUES (?, ?) ON DUPLICATE KEY UPDATE pin_hash = VALUES(pin_hash)';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$id, $hash]);
    if ($createOnly && $stmt->rowCount() !== 1) profiles_error('pin_already_set', 409);
}

// Reserve an attempt atomically before verifying credentials. This persists across PHP sessions
// and is shared by ordinary switches and recovery attempts for the same account.
function profiles_attempt(PDO $pdo, string $kind, string $identity, int $limit = 5): string
{
    $bucket = hash('sha256', $kind . ':' . $identity);
    $now = time();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT IGNORE INTO profile_switch_attempts (bucket, attempts, expires_at) VALUES (?, 0, ?)')
            ->execute([$bucket, $now + 900]);
        $stmt = $pdo->prepare('SELECT attempts, expires_at FROM profile_switch_attempts WHERE bucket = ? FOR UPDATE');
        $stmt->execute([$bucket]);
        $row = $stmt->fetch();
        $expired = (int)$row['expires_at'] <= $now;
        if (!$expired && (int)$row['attempts'] >= $limit) {
            $pdo->commit();
            profiles_error('too_many_attempts', 429);
        }
        $pdo->prepare('UPDATE profile_switch_attempts SET attempts = ?, expires_at = ? WHERE bucket = ?')
            ->execute([$expired ? 1 : (int)$row['attempts'] + 1, $expired ? $now + 900 : (int)$row['expires_at'], $bucket]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $bucket;
}

function profiles_clear_attempt(PDO $pdo, string $bucket): void
{
    $pdo->prepare('DELETE FROM profile_switch_attempts WHERE bucket = ?')->execute([$bucket]);
}

function profiles_password(PDO $pdo, array $user, array $input): void
{
    $password = $input['password'] ?? null;
    if (!is_string($password) || $password === '' || strlen($password) > 4096) profiles_error('invalid_credentials', 401);
    $bucket = profiles_attempt($pdo, 'password', (string)$user['id']);
    if (!password_verify($password, (string)$user['password_hash'])) profiles_error('invalid_credentials', 401);
    profiles_clear_attempt($pdo, $bucket);
}

function profiles_verify_pin(PDO $pdo, array $user, array $input): void
{
    $id = (int)$user['id'];
    $pin = profiles_pin('pin', $input);
    $hash = profiles_pin_hash($pdo, $id);
    if ($hash === null) profiles_error('pin_required', 409);
    $bucket = profiles_attempt($pdo, 'pin', (string)$id);
    if (!password_verify(profiles_pin_material($pin, $id), $hash)) profiles_error('invalid_pin', 401);
    profiles_clear_attempt($pdo, $bucket);
}

function profiles_fingerprint(array $user): string
{
    return hash('sha256', (string)$user['password_hash'] . ':' . $user['role']);
}

function profiles_grant(array $user): void
{
    $id = (int)$user['id'];
    // Array order tracks most recently activated profiles.
    unset($_SESSION['psyspace_profile_grants'][$id]);
    $_SESSION['psyspace_profile_grants'][$id] = [
        'fingerprint' => profiles_fingerprint($user),
        'expires' => time() + PROFILE_TTL,
    ];
}

function profiles_granted(PDO $pdo): array
{
    $result = [];
    foreach (($_SESSION['psyspace_profile_grants'] ?? []) as $id => $grant) {
        $user = profiles_user($pdo, (int)$id);
        if (!$user || (int)($grant['expires'] ?? 0) <= time()
            || !hash_equals((string)($grant['fingerprint'] ?? ''), profiles_fingerprint($user))) {
            unset($_SESSION['psyspace_profile_grants'][$id]);
            continue;
        }
        $result[(int)$id] = $user;
    }
    return $result;
}

function profiles_public(PDO $pdo, array $user): array
{
    return [
        'id' => (int)$user['id'], 'full_name' => (string)$user['full_name'],
        'login' => (string)$user['login'], 'role' => (string)$user['role'],
        'has_pin' => profiles_pin_hash($pdo, (int)$user['id']) !== null,
    ];
}

function profiles_activate(array $user): never
{
    profiles_grant($user);
    unset($_SESSION['psyspace_profile_pending']);
    $_SESSION['psyspace_user_id'] = (int)$user['id'];
    $_SESSION['psyspace_last_activity'] = time();
    // Rotate CSRF on every account boundary. Keep the existing PHP session ID
    // because parallel legacy requests renew its cookie; the login itself rotates it.
    $_SESSION['psyspace_csrf'] = bin2hex(random_bytes(32));
    psyspace_json(['ok' => true]);
}

function profiles_end(): never
{
    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $params['path'],
        'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
    session_destroy();
    psyspace_json(['ok' => true, 'locked' => false]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) profiles_error('method_not_allowed', 405);
    psyspace_check_same_origin();
    psyspace_start_session();
    $pdo = psyspace_db();
    $activeId = (int)($_SESSION['psyspace_user_id'] ?? 0);
    $legacy = !empty($_SESSION['psyspace_original_user_id']) || !empty($_SESSION['psyspace_acting_as_user_id']);
    $active = !$legacy && $activeId ? profiles_user($pdo, $activeId) : null;
    $pending = !$activeId ? (int)($_SESSION['psyspace_profile_pending'] ?? 0) : 0;
    if (!$active && !$pending) {
        if ($method === 'GET') psyspace_json(['ok' => true, 'available' => false]);
        profiles_error('forbidden', 403);
    }
    profiles_available($pdo);
    $grants = profiles_granted($pdo);
    if ($pending && !isset($grants[$pending])) {
        if ($method === 'GET') psyspace_json(['ok' => true, 'available' => false]);
        profiles_error('profile_unavailable', 409);
    }

    if ($method === 'GET') {
        if (empty($_SESSION['psyspace_csrf'])) $_SESSION['psyspace_csrf'] = bin2hex(random_bytes(32));
        $profiles = [];
        foreach (array_reverse($grants, true) as $id => $user) {
            if ($id !== $activeId && (!$pending || $id === $pending)) $profiles[] = profiles_public($pdo, $user);
        }
        psyspace_json(['ok' => true, 'available' => true, 'locked' => (bool)$pending,
            'current' => $active ? profiles_public($pdo, $active) : null,
            'profiles' => $profiles, 'csrf_token' => $_SESSION['psyspace_csrf']]);
    }

    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $action = $input['action'] ?? '';
    if ($pending && $action === 'forget') profiles_end();

    if ($action === 'add' && $active) {
        if (!isset($grants[$activeId]) && count($grants) >= PROFILE_LIMIT - 1) profiles_error('profile_limit', 409);
        $login = $input['login'] ?? '';
        if (!is_string($login) || trim($login) === '' || strlen($login) > 190) profiles_error('invalid_credentials', 401);
        // Limit attempts even for nonexistent logins or when varying the target.
        $actorBucket = profiles_attempt($pdo, 'add', (string)$activeId, 10);
        $stmt = $pdo->prepare('SELECT id FROM users WHERE login = ? LIMIT 1');
        $stmt->execute([trim($login)]);
        $target = profiles_user($pdo, (int)$stmt->fetchColumn());
        if (!$target) profiles_error('invalid_credentials', 401);
        $id = (int)$target['id'];
        profiles_password($pdo, $target, $input);
        if ($id === $activeId) profiles_error('already_current', 409);
        if (!isset($grants[$id]) && count($grants) + (isset($grants[$activeId]) ? 0 : 1) >= PROFILE_LIMIT) profiles_error('profile_limit', 409);
        if (profiles_pin_hash($pdo, $id) !== null) {
            if (($input['reset_pin'] ?? false) === true) {
                profiles_save_pin($pdo, $id, profiles_pin('pin', $input));
                profiles_clear_attempt($pdo, hash('sha256', 'pin:' . $id));
            } else {
                profiles_verify_pin($pdo, $target, $input);
            }
        } else {
            profiles_save_pin($pdo, $id, profiles_pin('pin', $input), true);
        }
        profiles_clear_attempt($pdo, $actorBucket);
        profiles_grant($active);
        profiles_activate($target);
    }

    if ($action === 'set_pin' && $active) {
        profiles_password($pdo, $active, $input);
        profiles_save_pin($pdo, $activeId, profiles_pin('new_pin', $input));
        profiles_clear_attempt($pdo, hash('sha256', 'pin:' . $activeId));
        psyspace_json(['ok' => true]);
    }

    if ($action === 'switch' || $action === 'resume') {
        $id = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id || !isset($grants[$id]) || $id === $activeId
            || ($action === 'resume' ? $pending !== $id : !$active)) profiles_error('profile_unavailable', 409);
        $target = $grants[$id];
        if (($input['recover'] ?? false) === true) {
            profiles_password($pdo, $target, $input);
            profiles_save_pin($pdo, $id, profiles_pin('new_pin', $input));
            profiles_clear_attempt($pdo, hash('sha256', 'pin:' . $id));
        } else {
            profiles_verify_pin($pdo, $target, $input);
        }
        if ($active) profiles_grant($active);
        profiles_activate($target);
    }

    if ($action === 'logout' && $active) {
        unset($grants[$activeId], $_SESSION['psyspace_profile_grants'][$activeId]);
        if (!$grants) profiles_end();
        // Revoke the current account before asking for the previous PIN.
        unset($_SESSION['psyspace_user_id']);
        $_SESSION['psyspace_profile_pending'] = (int)array_key_last($grants);
        $_SESSION['psyspace_csrf'] = bin2hex(random_bytes(32));
        psyspace_json(['ok' => true, 'locked' => true]);
    }

    profiles_error('invalid_action');
} catch (Throwable $e) {
    error_log('[PsySpace] Profile switching failed: ' . $e->getMessage());
    profiles_error('server_error', 500);
}
