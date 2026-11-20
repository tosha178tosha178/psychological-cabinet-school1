<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

arbr_start_session();

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store');

if (!empty($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

$error = '';
$login = '';

if (empty($_SESSION['login_csrf'])) {
    $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login = trim((string) ($_POST['login'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $csrf = (string) ($_POST['csrf'] ?? '');

    if (
        !hash_equals(
            (string) $_SESSION['login_csrf'],
            $csrf
        )
    ) {
        $error = 'Сессия формы истекла. Обнови страницу и попробуй снова.';
    } elseif ($login === '' || $password === '') {
        $error = 'Введи логин и пароль.';
    } elseif (strlen($login) > 190 || strlen($password) > 1024) {
        $error = 'Проверь введённые данные.';
    } else {
        try {
            $pdo = arbr_db();

            $stmt = $pdo->prepare(
                'SELECT
                    id,
                    username,
                    password_hash,
                    display_name,
                    role,
                    status
                 FROM arbr_users
                 WHERE username = :username
                 LIMIT 1'
            );

            $stmt->execute(['username' => $login]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$user ||
                !password_verify(
                    $password,
                    (string) $user['password_hash']
                ) ||
                (string) $user['status'] !== 'active'
            ) {
                $error = 'Неверный логин или пароль либо учётная запись неактивна.';
            } else {
                $userRole = (string) $user['role'];

                if (
                    !in_array(
                        $userRole,
                        ['director', 'admin', 'employee', 'tester', 'marketer', 'it', 'accountant'],
                        true
                    )
                ) {
                    $error = 'У этой учётной записи нет доступа к панели управления.';
                } else {
                    $admin = null;

                    /*
                     * Административная запись обязательна
                     * только для директора и администратора.
                     */
                    if (
                        in_array(
                            $userRole,
                            ['director', 'admin'],
                            true
                        )
                    ) {
                        $adminStmt = $pdo->prepare(
                            'SELECT admin_role, permissions
                             FROM arbr_admins
                             WHERE user_id = :user_id
                             LIMIT 1'
                        );

                        $adminStmt->execute([
                            'user_id' => (int) $user['id'],
                        ]);

                        $admin = $adminStmt->fetch(PDO::FETCH_ASSOC);

                        if (!$admin) {
                            $error = 'Для учётной записи не настроены административные права.';
                        }
                    }

                    if ($error === '') {
                        session_regenerate_id(true);

                        $permissions = [];
                        $adminRole = '';

                        if ($admin) {
                            $adminRole = (string) $admin['admin_role'];
                            $permissions = $admin['permissions'] ?? [];

                            if (is_string($permissions)) {
                                $decoded = json_decode(
                                    $permissions,
                                    true
                                );

                                $permissions = is_array($decoded)
                                    ? $decoded
                                    : [];
                            } elseif (!is_array($permissions)) {
                                $permissions = [];
                            }
                        }

                        $_SESSION['user_id'] = (int) $user['id'];
                        $_SESSION['username'] =
                            (string) $user['username'];

                        $_SESSION['display_name'] =
                            (string) (
                                $user['display_name']
                                ?: $user['username']
                            );

                        $_SESSION['role'] = $userRole;
                        $_SESSION['admin_role'] = $adminRole;
                        $_SESSION['permissions'] = $permissions;
                        $_SESSION['csrf_token'] =
                            bin2hex(random_bytes(32));

                        unset($_SESSION['login_csrf']);

                        $update = $pdo->prepare(
                            'UPDATE arbr_users
                             SET last_login_at = CURRENT_TIMESTAMP
                             WHERE id = :id'
                        );

                        $update->execute([
                            'id' => (int) $user['id'],
                        ]);

                        header('Location: index.php');
                        exit;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('ARBR login error: ' . $e->getMessage());

            $error = 'Не удалось выполнить вход. Проверь подключение к базе данных.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Вход — ARBR Agent Hub</title>

    <style>
        :root {
            color-scheme: dark;
            --bg: #06120f;
            --panel: rgba(10, 30, 25, .94);
            --line: rgba(72, 225, 165, .24);
            --green: #4de6a4;
            --cyan: #54dbe5;
            --text: #e8fff4;
            --muted: #9ab9ad;
            --danger: #ffaaa8;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 22px;

            background:
                radial-gradient(
                    ellipse at 20% 15%,
                    rgba(0, 190, 125, .16),
                    transparent 42%
                ),
                radial-gradient(
                    ellipse at 85% 80%,
                    rgba(0, 175, 210, .13),
                    transparent 40%
                ),
                var(--bg);

            color: var(--text);
            font-family:
                -apple-system,
                BlinkMacSystemFont,
                "Segoe UI",
                sans-serif;
        }

        .login-card {
            width: min(100%, 420px);
            padding: 30px;
            border: 1px solid var(--line);
            border-radius: 24px;
            background: var(--panel);

            box-shadow:
                0 20px 80px rgba(0, 0, 0, .38),
                0 0 38px rgba(30, 220, 145, .07);
        }

        .logo {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 24px;
        }

        .logo-mark {
            width: 48px;
            height: 48px;
            display: grid;
            place-items: center;
            border: 1px solid rgba(77, 230, 164, .5);
            border-radius: 16px;
            color: var(--green);
            font-size: 24px;
            box-shadow: 0 0 24px rgba(77, 230, 164, .12);
        }

        .logo-title {
            margin: 0;
            font-size: 22px;
            letter-spacing: .12em;
        }

        .logo-subtitle {
            margin-top: 4px;
            color: var(--muted);
            font-size: 12px;
        }

        h2 {
            margin: 0 0 8px;
            font-size: 25px;
        }

        .intro {
            margin: 0 0 24px;
            color: var(--muted);
            line-height: 1.5;
            font-size: 14px;
        }

        label {
            display: block;
            margin: 16px 0 8px;
            font-size: 13px;
            color: #c5e8da;
        }

        input {
            width: 100%;
            min-height: 48px;
            padding: 12px 14px;
            border: 1px solid rgba(150, 205, 184, .22);
            border-radius: 12px;
            outline: none;
            background: rgba(2, 13, 10, .72);
            color: var(--text);
            font: inherit;
        }

        input:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(77, 230, 164, .1);
        }

        button {
            width: 100%;
            min-height: 49px;
            margin-top: 22px;
            border: 0;
            border-radius: 12px;
            background: linear-gradient(110deg, #39d99a, #53dce2);
            color: #042018;
            font-size: 15px;
            font-weight: 750;
            cursor: pointer;
        }

        button:focus-visible {
            outline: 2px solid white;
            outline-offset: 3px;
        }

        .error {
            margin-top: 16px;
            padding: 12px 14px;
            border: 1px solid rgba(255, 120, 120, .3);
            border-radius: 12px;
            background: rgba(150, 30, 35, .16);
            color: var(--danger);
            font-size: 13px;
            line-height: 1.5;
        }

        .footer {
            margin-top: 22px;
            color: var(--muted);
            text-align: center;
            font-size: 12px;
        }
    </style>
</head>

<body>
    <main class="login-card">
        <div class="logo">
            <div class="logo-mark" aria-hidden="true">✳</div>

            <div>
                <h1 class="logo-title">ARBR</h1>
                <div class="logo-subtitle">MULTI-AGENT NETWORK</div>
            </div>
        </div>

        <h2>Вход в панель</h2>

        <p class="intro">
            Войди в рабочее пространство ARBR Agent Hub.
        </p>

        <form
            method="post"
            action="login.php"
            autocomplete="on"
        >
            <input
                type="hidden"
                name="csrf"
                value="<?= htmlspecialchars(
                    $_SESSION['login_csrf'],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>"
            >

            <label for="login">Логин</label>

            <input
                id="login"
                name="login"
                type="text"
                value="<?= htmlspecialchars(
                    $login,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>"
                autocomplete="username"
                maxlength="190"
                required
                autofocus
            >

            <label for="password">Пароль</label>

            <input
                id="password"
                name="password"
                type="password"
                autocomplete="current-password"
                maxlength="1024"
                required
            >

            <button type="submit">
                Войти в ARBR
            </button>
        </form>

        <details style="margin-top:16px">
            <summary style="text-align:center;color:var(--cyan);font-size:13px;cursor:pointer">
                Забыли пароль?
            </summary>
            <form id="passwordResetForm" style="margin-top:14px">
                <p class="intro" style="margin-bottom:12px">
                    Заявка появится в разделе «Ещё» у директора ARBR.
                    Новый пароль может установить только директор.
                </p>
                <label for="resetUsername">Логин</label>
                <input id="resetUsername" name="username" type="text"
                    maxlength="64" pattern="[A-Za-z0-9._-]{3,64}" required
                    value="<?= htmlspecialchars($login, ENT_QUOTES, 'UTF-8') ?>">
                <label for="resetNote">Пояснение (необязательно)</label>
                <input id="resetNote" name="note" type="text" maxlength="500"
                    placeholder="Необязательное пояснение">
                <button type="submit" id="resetSubmit">Отправить заявку директору</button>
                <div id="resetStatus" role="status" aria-live="polite"
                    style="margin-top:12px;font-size:13px"></div>
            </form>
        </details>

        <?php if ($error !== ''): ?>
            <div class="error" role="alert">
                <?= htmlspecialchars(
                    $error,
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>
            </div>
        <?php endif; ?>

        <div class="footer">
            Защищённый доступ · ARBR Agent Hub
        </div>
    </main>

    <script>
    (() => {
        const form = document.getElementById('passwordResetForm');
        if (!form) return;
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const status = document.getElementById('resetStatus');
            const button = document.getElementById('resetSubmit');
            status.textContent = '';
            button.disabled = true;
            button.textContent = 'Отправляем…';
            try {
                const response = await fetch('api.php?action=request_password_reset', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                    body: JSON.stringify({
                        username: document.getElementById('resetUsername').value.trim(),
                        note: document.getElementById('resetNote').value.trim()
                    })
                });
                const data = await response.json();
                if (!response.ok || !data.ok) throw new Error(data.error || 'Не удалось отправить заявку.');
                status.textContent = data.message || 'Заявка отправлена директору ARBR.';
                form.reset();
            } catch (error) {
                status.textContent = error.message || 'Ошибка соединения. Попробуй ещё раз.';
                status.style.color = 'var(--danger)';
            } finally {
                button.disabled = false;
                button.textContent = 'Отправить заявку директору';
            }
        });
    })();
    </script>
</body>
</html>
