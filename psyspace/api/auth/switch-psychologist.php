<?php
declare(strict_types=1);

require_once __DIR__ . '/../_init.php';
require_once __DIR__ . '/../permissions.php';

psyspace_require_method('POST');
psyspace_check_same_origin();

try {
    $pdo = psyspace_db();
    $currentUser = psyspace_require_auth($pdo);
    psyspace_require_csrf_header();
    $input = psyspace_read_json();
    $action = (string)($input['action'] ?? '');

    if ($action === 'connect') {
        // Подключение разрешено из собственной активной сессии администратора или классного руководителя.
        if (!in_array(($currentUser['role'] ?? ''), ['admin', 'class_teacher'], true)
            || !empty($_SESSION['psyspace_original_user_id'])
            || !empty($_SESSION['psyspace_acting_as_user_id'])
        ) {
            psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
        }

        $login = trim((string)($input['login'] ?? ''));
        $password = (string)($input['password'] ?? '');
        if ($login === '' || $password === '' || strlen($login) > 190 || strlen($password) > 4096) {
            psyspace_json(['ok' => false, 'error' => 'invalid_credentials'], 400);
        }

        $stmt = $pdo->prepare(
            'SELECT id, login, password_hash, full_name, role, is_active
             FROM users
             WHERE login = :login
             LIMIT 1'
        );
        $stmt->execute(['login' => $login]);
        $psychologist = $stmt->fetch();

        // Не раскрываем, существует ли логин: неверные данные и неподходящая роль
        // возвращают один и тот же ответ.
        // Классный руководитель может подключить как отдельную учётную запись психолога,
        // так и администратора платформы (психолога, работающего под ролью admin).
        // Администратор, в свою очередь, сохраняет прежний сценарий подключения психолога.
        $allowedTargetRoles = ($currentUser['role'] ?? '') === 'class_teacher'
            ? ['psychologist', 'admin']
            : ['psychologist'];

        if (!$psychologist
            || (int)$psychologist['is_active'] !== 1
            || !in_array(($psychologist['role'] ?? ''), $allowedTargetRoles, true)
            || !password_verify($password, (string)$psychologist['password_hash'])
        ) {
            psyspace_json(['ok' => false, 'error' => 'invalid_credentials'], 401);
        }

        // Меняем идентификатор сессии при повышении привилегий, но не удаляем
        // прежнюю запись сессии: параллельные запросы страницы не должны потерять
        // исходную авторизацию классного руководителя.
        if (!session_regenerate_id(false)) {
            psyspace_json(['ok' => false, 'error' => 'session_rotation_failed'], 500);
        }
        setcookie(session_name(), session_id(), [
            'expires' => time() + 31536000,
            'path' => '/psyspace/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        $_SESSION['psyspace_original_user_id'] = (int)$currentUser['id'];
        $_SESSION['psyspace_acting_as_user_id'] = (int)$psychologist['id'];
        $_SESSION['psyspace_user_id'] = (int)$psychologist['id'];
        $_SESSION['psyspace_last_activity'] = time();
        $_SESSION['psyspace_csrf'] = bin2hex(random_bytes(32));

        psyspace_json([
            'ok' => true,
            'mode' => 'psychologist',
            'user' => [
                'id' => (int)$psychologist['id'],
                'login' => (string)$psychologist['login'],
                'full_name' => (string)$psychologist['full_name'],
                'role' => (string)$psychologist['role'],
            ],
            'csrf_token' => $_SESSION['psyspace_csrf'],
        ]);
    }

    if ($action === 'disconnect') {
        $originalTeacherId = (int)($_SESSION['psyspace_original_user_id'] ?? 0);
        $actingPsychologistId = (int)($_SESSION['psyspace_acting_as_user_id'] ?? 0);
        if ($originalTeacherId < 1 || $actingPsychologistId !== (int)$currentUser['id']) {
            psyspace_json(['ok' => false, 'error' => 'no_active_psychologist'], 409);
        }

        $teacherStmt = $pdo->prepare(
            "SELECT id, login, full_name, role
             FROM users
             WHERE id = :id AND role IN ('admin', 'class_teacher') AND is_active = 1
             LIMIT 1"
        );
        $teacherStmt->execute(['id' => $originalTeacherId]);
        $teacher = $teacherStmt->fetch();
        if (!$teacher) {
            // Не уничтожаем текущую сессию психолога: это не выход из кабинета.
            // Оставляем подключение активным и сообщаем, что исходный профиль недоступен.
            psyspace_json(['ok' => false, 'error' => 'teacher_account_unavailable'], 409);
        }

        // Возвращаем исходного пользователя в той же PHP-сессии. Не удаляем
        // сессию, в которой сохранена авторизация классного руководителя.
        if (!session_regenerate_id(false)) {
            psyspace_json(['ok' => false, 'error' => 'session_rotation_failed'], 500);
        }
        setcookie(session_name(), session_id(), [
            'expires' => time() + 31536000,
            'path' => '/psyspace/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        $_SESSION['psyspace_user_id'] = (int)$teacher['id'];
        $_SESSION['psyspace_last_activity'] = time();
        $_SESSION['psyspace_csrf'] = bin2hex(random_bytes(32));
        unset($_SESSION['psyspace_original_user_id'], $_SESSION['psyspace_acting_as_user_id']);

        psyspace_json([
            'ok' => true,
            'mode' => (string)$teacher['role'],
            'user' => [
                'id' => (int)$teacher['id'],
                'login' => (string)$teacher['login'],
                'full_name' => (string)$teacher['full_name'],
                'role' => (string)$teacher['role'],
            ],
            'csrf_token' => $_SESSION['psyspace_csrf'],
        ]);
    }

    psyspace_json(['ok' => false, 'error' => 'invalid_action'], 400);
} catch (Throwable $e) {
    error_log('[PsySpace] Temporary psychologist connection failed: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
