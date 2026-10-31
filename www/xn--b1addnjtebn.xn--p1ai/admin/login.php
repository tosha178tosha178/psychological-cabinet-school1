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

if (
    !empty($_SESSION['arbr_admin_authenticated']) &&
    !empty($_SESSION['arbr_admin_login_time']) &&
    !empty($_SESSION['arbr_admin_last_activity']) &&
    time() - (int) $_SESSION['arbr_admin_login_time'] <= 28800 &&
    time() - (int) $_SESSION['arbr_admin_last_activity'] <= 1800
) {
    header('Location: index.php', true, 303);
    exit;
}

$error = '';
$now = time();

if (
    !isset($_SESSION['arbr_login_attempts']) ||
    !isset($_SESSION['arbr_login_window']) ||
    $now - (int) $_SESSION['arbr_login_window'] >= 900
) {
    $_SESSION['arbr_login_attempts'] = 0;
    $_SESSION['arbr_login_window'] = $now;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedCsrf = $_POST['csrf'] ?? '';
    $expectedCsrf = $_SESSION['arbr_login_csrf'] ?? '';

    if (
        !is_string($submittedCsrf) ||
        !is_string($expectedCsrf) ||
        $expectedCsrf === '' ||
        !hash_equals($expectedCsrf, $submittedCsrf)
    ) {
        $error = 'Проверка безопасности не пройдена. Обновите страницу и попробуйте снова.';
        $_SESSION['arbr_login_csrf'] = bin2hex(random_bytes(32));
    } elseif ((int) $_SESSION['arbr_login_attempts'] >= 5) {
        $error = 'Слишком много попыток. Подождите 15 минут.';
    } else {
        $_SESSION['arbr_login_attempts'] =
            (int) $_SESSION['arbr_login_attempts'] + 1;

        $configPath = dirname(__DIR__, 3) . '/arbr-private/admin-config.php';

        if (!is_file($configPath)) {
            http_response_code(500);
            exit('Ошибка конфигурации панели администратора.');
        }

        $config = require $configPath;

        if (
            !is_array($config) ||
            empty($config['admin_password_hash']) ||
            !is_string($config['admin_password_hash'])
        ) {
            http_response_code(500);
            exit('Ошибка конфигурации панели администратора.');
        }

        $password = $_POST['password'] ?? '';

        if (
            is_string($password) &&
            password_verify($password, $config['admin_password_hash'])
        ) {
            session_regenerate_id(true);

            $_SESSION['arbr_admin_authenticated'] = true;
            $_SESSION['arbr_admin_login_time'] = time();
            $_SESSION['arbr_admin_last_activity'] = time();
            $_SESSION['arbr_admin_csrf'] = bin2hex(random_bytes(32));

            unset(
                $_SESSION['arbr_login_attempts'],
                $_SESSION['arbr_login_window'],
                $_SESSION['arbr_login_csrf']
            );

            header('Location: index.php', true, 303);
            exit;
        }

        $error = 'Неверный пароль.';
        $_SESSION['arbr_login_csrf'] = bin2hex(random_bytes(32));
    }
}

$_SESSION['arbr_login_csrf'] = bin2hex(random_bytes(32));
$formCsrf = $_SESSION['arbr_login_csrf'];
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Вход администратора ARBR</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;background:#f3f5f2;color:#263329;font:16px Arial,sans-serif}
.card{width:100%;max-width:420px;background:#fff;padding:24px;border-radius:14px;box-shadow:0 4px 20px rgba(0,0,0,.08)}
h1{font-size:23px;margin:0 0 10px}
p{line-height:1.5;color:#555}
label{display:block;margin:20px 0 8px;font-weight:bold}
input[type=password]{width:100%;padding:13px;border:1px solid #b9c4bb;border-radius:8px;font-size:16px}
button{width:100%;margin-top:18px;padding:13px;border:0;border-radius:8px;background:#245d39;color:white;font-size:16px;cursor:pointer}
.error{padding:12px;border-radius:8px;background:#fff0f0;color:#a21e1e;line-height:1.5}
</style>
</head>
<body>
<main class="card">
<h1>ARBR — вход администратора</h1>
<p>Введите пароль для доступа к панели управления.</p>

<?php if ($error !== ''): ?>
<p class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>

<form method="post" action="login.php">
<input type="hidden" name="csrf" value="<?= htmlspecialchars($formCsrf, ENT_QUOTES, 'UTF-8') ?>">
<label for="password">Пароль администратора</label>
<input id="password" name="password" type="password" autocomplete="current-password" required>
<button type="submit">Войти</button>
</form>
</main>
</body>
</html>



