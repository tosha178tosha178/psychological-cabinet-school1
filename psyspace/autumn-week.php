<?php
/**
 * Autumn Psychology Week module, standalone PHP/MySQL.
 * Deployment URL: /psyspace/autumn-week.php
 * Configure DB credentials below or replace with the school's existing PDO bootstrap.
 */
declare(strict_types=1);
session_start();
date_default_timezone_set('Europe/Moscow');

require_once __DIR__ . '/api/db.php';
try {
    $pdo = psyspace_db();
} catch (Throwable $e) {
    error_log('[Autumn Week] DB connection error: ' . $e->getMessage());
    http_response_code(503);
    exit('Модуль временно недоступен.');
}

// Dates and daily content (Moscow time)
$days = [
    '2026-11-23' => [
        'number'=>1, 'title'=>'Узнай себя', 'subtitle'=>'Эмоции и настроение',
        'intro'=>'Сегодня можно остановиться на минуту и заметить, что происходит внутри тебя. Любые эмоции нормальны — важно научиться их замечать.',
        'kind'=>'day1'
    ],
    '2026-11-24' => [
        'number'=>2, 'title'=>'Научись справляться', 'subtitle'=>'Что помогает, когда трудно',
        'intro'=>'Когда что-то не получается или эмоции становятся сильными, не обязательно реагировать сразу. Попробуй пройти несколько шагов.',
        'kind'=>'coping'
    ],
    '2026-11-25' => [
        'number'=>3, 'title'=>'Моё настроение сегодня', 'subtitle'=>'Короткий опрос о самочувствии',
        'intro'=>'Это короткая добровольная отметка о том, как ты чувствуешь себя сегодня. Здесь нет правильных или неправильных ответов.',
        'kind'=>'mood'
    ],
    '2026-11-26' => [
        'number'=>4, 'title'=>'День поддержки', 'subtitle'=>'От переживаний к действиям',
        'intro'=>'Сегодня попробуем превратить переживание в небольшой конкретный шаг и вспомним, где можно получить поддержку. В конце — несколько слов обратной связи о Неделе психологии.',
        'kind'=>'support'
    ],
    '2026-11-27' => [
        'number'=>5, 'title'=>'Завершение недели психологии', 'subtitle'=>'Что я беру с собой дальше',
        'intro'=>'В последний день предлагаем вспомнить, что было полезным, какую мысль ты забираешь с собой и что можно попробовать в дальнейшем.',
        'kind'=>'reflection'
    ],
];
$today = date('Y-m-d');
$day = $days[$today] ?? null;

if (empty($_SESSION['aw_csrf'])) $_SESSION['aw_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['aw_csrf'];
$notice = '';
$participant = $_SESSION['aw_user'] ?? null;\n$group = (string)($_GET['group'] ?? '');\nif (!in_array($group, ['student','employee','parent'], true)) $group = '';\n$classFolder = trim((string)($_GET['class'] ?? ''));\nif ($group !== 'student' || !preg_match('/^(?:[1-9]|10|11)(?:[АБВГДЕЖЗИ])?$/u', $classFolder)) $classFolder = '';\nif ($group === 'employee') $classFolder = 'Сотрудник';\nif ($group === 'parent') $classFolder = 'Родитель';\n

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function clean_surname(string $s): string { return trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? ''); }
function clean_name(string $s): string { return trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? ''); }
function name_key(string $s): string { return mb_strtolower(trim($s), 'UTF-8'); }

// Authentication actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf'] ?? '');
    if (!hash_equals($csrf, $postedToken)) {
        $notice = 'Срок формы истёк. Обнови страницу и попробуй снова.';
    } elseif (($_POST['action'] ?? '') === 'register' || ($_POST['action'] ?? '') === 'login') {
        if (!isset($_SESSION['aw_auth_attempts'])) $_SESSION['aw_auth_attempts'] = 0;
        if ($_SESSION['aw_auth_attempts'] >= 10) {
            $notice = 'Слишком много попыток. Попробуй позже.';
        } else {
            $surname = clean_surname((string)($_POST['surname'] ?? ''));
            $firstName = clean_name((string)($_POST['first_name'] ?? ''));
            $className = clean_name((string)($_POST['class_name'] ?? ''));
            $participantType = (string)($_POST['participant_type'] ?? 'student');
            $allowedTypes = ['student', 'employee', 'parent'];
            if (!in_array($participantType, $allowedTypes, true)) $participantType = 'student';
            $secret = trim((string)($_POST['secret'] ?? ''));
            if (mb_strlen($surname) < 2 || mb_strlen($surname) > 60 || mb_strlen($firstName) < 2 || mb_strlen($firstName) > 60 || ((($_POST['action'] ?? '') === 'register') && (mb_strlen($className) < 1 || mb_strlen($className) > 30)) || mb_strlen($secret) < 3 || mb_strlen($secret) > 80) {
                $notice = 'Заполни фамилию, имя и класс. Секретное слово должно быть не менее 3 символов.';
            } elseif (($_POST['action'] ?? '') === 'register') {
                $hash = password_hash($secret, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare('INSERT INTO autumn_week_users (surname, first_name, class_name, participant_type, secret_hash, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
                $stmt->execute([$surname, $firstName, $className, $participantType, $hash]);
                $_SESSION['aw_user'] = ['id'=>(int)$pdo->lastInsertId(), 'surname'=>$surname, 'first_name'=>$firstName, 'class_name'=>$className, 'participant_type'=>$participantType];
                $_SESSION['aw_auth_attempts'] = 0;
                $participant = $_SESSION['aw_user'];
                $notice = 'Личный доступ создан. Добро пожаловать!';
            } else {
                $stmt = $pdo->prepare('SELECT id, surname, first_name, class_name, participant_type, secret_hash FROM autumn_week_users WHERE surname = ? ORDER BY id DESC');
                $stmt->execute([$surname]);
                $found = null;
                 foreach ($stmt->fetchAll() as $row) {
                    if (name_key((string)$row['first_name']) === name_key($firstName) && password_verify($secret, $row['secret_hash'])) { $found = $row; break; }
                }
                if ($found) {
                    $_SESSION['aw_user'] = ['id'=>(int)$found['id'], 'surname'=>$found['surname'], 'first_name'=>$found['first_name'], 'class_name'=>$found['class_name'] ?? '', 'participant_type'=>$found['participant_type'] ?? 'student'];
                    $_SESSION['aw_auth_attempts'] = 0;
                    $participant = $_SESSION['aw_user'];
                    $notice = 'С возвращением!';
                } else {
                    $_SESSION['aw_auth_attempts']++;
                    $notice = 'Не удалось найти профиль. Проверь фамилию, имя и секретное слово или зарегистрируйся заново.';
                }
            }
        }
    } elseif (($_POST['action'] ?? '') === 'save_response' && $participant) {
        $payload = [];
        $type = $day['kind'] ?? '';
        if ($type === 'coping') {
            $payload = [
                'emotion'=>substr((string)($_POST['emotion'] ?? ''),0,120),
                'situation'=>substr((string)($_POST['situation'] ?? ''),0,500),
                'step'=>substr((string)($_POST['step'] ?? ''),0,500),
                'help'=>substr((string)($_POST['help'] ?? ''),0,120)
            ];
        } elseif ($type === 'mood') {
            $payload = [
                'mood'=>substr((string)($_POST['mood'] ?? ''),0,40),
                'energy'=>substr((string)($_POST['energy'] ?? ''),0,40),
                'support'=>substr((string)($_POST['support'] ?? ''),0,40)
            ];
        } elseif ($type === 'support') {
            $payload = [
                'action'=>substr((string)($_POST['action_step'] ?? ''),0,500),
                'support_person'=>substr((string)($_POST['support_person'] ?? ''),0,200),
                'feedback'=>substr((string)($_POST['feedback'] ?? ''),0,1000),
                'rating'=>substr((string)($_POST['rating'] ?? ''),0,20)
            ];
        } elseif ($type === 'day1') {
            $payload = [
                'emotion_observed'=>substr((string)($_POST['emotion_observed'] ?? ''),0,80),
                'what_helped'=>substr((string)($_POST['what_helped'] ?? ''),0,500)
            ];
        } elseif ($type === 'reflection') {
            $payload = [
                'week_reflection'=>substr((string)($_POST['week_reflection'] ?? ''),0,700),
                'useful_idea'=>substr((string)($_POST['useful_idea'] ?? ''),0,500),
                'next_step'=>substr((string)($_POST['next_step'] ?? ''),0,500)
            ];
        }
        if ($payload) {
            $stmt = $pdo->prepare('INSERT INTO autumn_week_responses (user_id, event_date, response_json, created_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE response_json = VALUES(response_json), updated_at = NOW()');
            $stmt->execute([$participant['id'], $today, json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            $notice = 'Ответ сохранён. Спасибо за участие!';
        }
    } elseif (($_POST['action'] ?? '') === 'logout') {
        unset($_SESSION['aw_user']); $participant = null; $notice = 'Выход выполнен.';
    }
}
// Read saved completion for this day
$completed = false; $saved = null;
if ($participant && $day) {
    $stmt = $pdo->prepare('SELECT response_json FROM autumn_week_responses WHERE user_id = ? AND event_date = ? LIMIT 1');
    $stmt->execute([$participant['id'], $today]);
    $row = $stmt->fetch();
    if ($row) { $completed = true; $saved = json_decode((string)$row['response_json'], true); }
}
?>
<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Осенняя неделя психологии — МБОУ «СОШ № 1»</title>
<style>
:root{--navy:#143a66;--green:#167a64;--gold:#f5c744;--bg:#f6f8f6;--ink:#20344d;--card:#fff;--muted:#607080}
*{box-sizing:border-box}body{margin:0;background:var(--bg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:var(--ink)}.wrap{max-width:850px;margin:auto;padding:18px 14px 42px}.top{text-align:center;color:var(--navy);padding:12px 0 18px}.top b{display:block;font-size:19px}.top small{color:var(--green)}.hero{background:linear-gradient(135deg,#167a64,#329779);color:#fff;border-radius:24px;padding:22px 18px;text-align:center;box-shadow:0 8px 22px #164c3020}.hero h1{font-size:clamp(24px,5vw,38px);line-height:1.08;margin:0 0 8px}.hero p{margin:0;opacity:.94}.datepill{display:inline-block;background:var(--gold);color:var(--navy);font-weight:800;border-radius:40px;padding:9px 18px;margin:16px 0 8px}.card{background:var(--card);border-radius:18px;padding:20px;margin:14px 0;box-shadow:0 3px 14px #18334a0d}.daytitle{display:flex;gap:10px;align-items:center}.daynum{background:#e4f2df;color:var(--green);border-radius:12px;padding:9px 13px;font-weight:800}.h2{font-size:22px;color:var(--navy);margin:4px 0}.muted{color:var(--muted)}label{display:block;font-weight:700;margin:12px 0 6px}input,select,textarea{width:100%;padding:12px;border:1px solid #d3dee5;border-radius:12px;font:inherit;background:white}textarea{min-height:90px;resize:vertical}button{background:var(--green);border:0;color:white;font:inherit;font-weight:800;padding:13px 18px;border-radius:12px;width:100%;margin-top:12px;cursor:pointer}button.secondary{background:#e7eef5;color:var(--navy)}.notice{background:#fff4d4;color:#5a4808;border-radius:12px;padding:12px;margin:12px 0}.row{display:flex;gap:10px;flex-wrap:wrap}.row>*{flex:1;min-width:180px}.task{background:#f1f6fa;border-radius:14px;padding:15px;margin:12px 0}.choices{display:grid;gap:8px}.choices label{margin:0;background:#f5f7fa;padding:12px;border-radius:12px;font-weight:500}.choices input{width:auto;margin-right:8px}.privacy{font-size:12px;color:#667788;line-height:1.5}.success{background:#e5f4e9;border-radius:12px;padding:14px;color:#175a3e}.footer{text-align:center;color:#718090;font-size:12px;margin-top:25px}.folder-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-top:16px}.folder{display:flex;align-items:center;gap:12px;text-decoration:none;color:var(--navy);background:#fff;border:1px solid #e4edf1;border-radius:16px;padding:16px;min-height:84px}.folder .emoji{font-size:26px}.folder strong{display:block}.folder small{display:block;color:var(--muted);margin-top:3px}.folder:hover{border-color:#70b99b;background:#f8fcf9}.folder.full{grid-column:1/-1}.backlink{display:inline-block;text-decoration:none;color:var(--green);font-weight:800;margin-bottom:8px}@media(max-width:520px){.folder-grid{grid-template-columns:1fr}}
</style></head><body><main class="wrap">
<div class="top"><b>МБОУ «СОШ № 1»</b><small>Психологическая служба школы</small></div>
<div class="hero"><h1>Осенняя неделя психологии</h1><p>23–27 ноября 2026 · забота о себе, эмоциях и отношениях</p></div>
<?php if ($notice): ?><div class="notice"><?=h($notice)?></div><?php endif; ?>
<?php if (!$day): ?>
<div class="card"><h2 class="h2">Неделя психологии завершена или ещё не началась</h2><p>Даты участия: 23–27 ноября 2026 года. Спасибо, что интересуешься психологическим благополучием!</p></div>
<?php elseif (!$participant && !$group): ?>
<div class="card"><h2 class="h2">Выбери раздел</h2><p class="muted">Перейди в нужную папку, чтобы открыть задания Недели психологии.</p><div class="folder-grid"><a class="folder full" href="?group=student"><span class="emoji">🎒</span><span><strong>Учащиеся</strong><small>Выбор класса</small></span></a><a class="folder" href="?group=employee"><span class="emoji">👩‍🏫</span><span><strong>Сотрудники</strong><small>Для педагогов и работников школы</small></span></a><a class="folder" href="?group=parent"><span class="emoji">👨‍👩‍👧</span><span><strong>Родители</strong><small>Для родителей и законных представителей</small></span></a></div></div>
<?php elseif (!$participant && $group === 'student' && !$classFolder): ?>
<div class="card"><a class="backlink" href="autumn-week.php">← Все разделы</a><h2 class="h2">Учащиеся · выбор класса</h2><p class="muted">Открой папку своего класса.</p><div class="folder-grid"><?php for ($grade=1;$grade<=11;$grade++): ?><a class="folder" href="?group=student&amp;class=<?=$grade?>"><span class="emoji">📁</span><span><strong><?=$grade?> класс</strong><small>Задание Недели психологии</small></span></a><?php endfor; ?></div></div>
<?php elseif (!$participant && $group): ?>
<div class="card"><a class="backlink" href="autumn-week.php">← Все разделы</a><h2 class="h2"><?= $group==='student' ? h($classFolder.' класс') : ($group==='employee' ? 'Сотрудники' : 'Родители') ?></h2><p class="muted">Создай личный доступ или войди, чтобы открыть сегодняшнее задание.</p>
<div class="card"><h2 class="h2">Твой личный доступ</h2><p>Создай личный доступ один раз, чтобы сохранять задания. При следующих посещениях введи фамилию, имя и секретное слово.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="register">
<label>Фамилия</label><input name="surname" maxlength="60" required autocomplete="family-name" placeholder="Только фамилия">
<label>Имя</label><input name="first_name" maxlength="60" required autocomplete="given-name" placeholder="Имя">
<label>Класс / категория</label><input name="class_name" maxlength="30" required value="<?=h($classFolder)?>" placeholder="Например, 5А">
<label>Кто ты?</label><select name="participant_type" required><option value="student">Учащийся</option><option value="employee">Сотрудник</option><option value="parent">Родитель</option></select>
<label>Секретное слово (не менее 3 символов)</label><input name="secret" minlength="3" maxlength="80" required autocomplete="new-password" placeholder="Придумай секретное слово"><button>Создать личный доступ</button></form>
<hr style="border:0;border-top:1px solid #e6edf1;margin:18px 0">
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="login"><h3>Уже участвовал?</h3><label>Фамилия</label><input name="surname" maxlength="60" required autocomplete="family-name"><label>Имя</label><input name="first_name" maxlength="60" required autocomplete="given-name"><label>Секретное слово</label><input name="secret" maxlength="80" required autocomplete="current-password"><button class="secondary">Продолжить</button></form>
</div>\n<?php endif; ?>\n<p class="privacy">Не используй секретное слово от личных аккаунтов. Оно нужно только для возвращения к заданиям Недели психологии.</p></div>
<?php else: ?>
<div class="card"><div class="daytitle"><span class="daynum">ДЕНЬ <?=$day['number']?></span><div><h2 class="h2"><?=h($day['title'])?></h2><div class="muted"><?=h($day['subtitle'])?></div></div></div>
<p><?=h($day['intro'])?></p><p class="muted">Класс: <?=h($participant['class_name'] ?? 'Не указан')?></p>
<?php if ($completed): ?><div class="success"><b>Сегодняшнее задание выполнено!</b><br>Ответ сохранён. Спасибо за участие.</div><?php endif; ?>
<?php if (!$completed && $day['kind']==='coping'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="save_response">
<div class="task"><h3>Практика «Стоп — Подумай — Действуй»</h3><ol><li>Остановись и не торопись реагировать.</li><li>Назови эмоцию, которую сейчас испытываешь.</li><li>Подумай, что вызвало её.</li><li>Выбери один небольшой безопасный шаг.</li></ol></div>
<label>Что ты можешь чувствовать в трудной ситуации?</label><select name="emotion" required><option value="">Выбери…</option><option>Злость</option><option>Тревога</option><option>Обида</option><option>Растерянность</option><option>Грусть</option><option>Другое / трудно определить</option></select>
<label>Представь трудную ситуацию. Что помогло бы тебе остановиться и подумать?</label><textarea name="situation" maxlength="500" placeholder="Можно ответить коротко или описать ситуацию без личных подробностей"></textarea>
<label>Какой небольшой шаг ты мог бы сделать?</label><textarea name="step" maxlength="500" required placeholder="Например: поговорить, попросить помощи, сделать паузу…"></textarea>
<label>К кому можно обратиться за поддержкой?</label><select name="help" required><option value="">Выбери…</option><option>Друг / подруга</option><option>Родитель / близкий взрослый</option><option>Классный руководитель</option><option>Педагог-психолог</option><option>Пока не знаю</option></select><button>Сохранить задание</button></form>
<?php elseif (!$completed && $day['kind']==='mood'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="save_response">
<label>Какое у тебя настроение сейчас?</label><div class="choices"><label><input type="radio" name="mood" value="Отличное" required> Отличное</label><label><input type="radio" name="mood" value="Хорошее"> Хорошее</label><label><input type="radio" name="mood" value="Спокойное"> Спокойное</label><label><input type="radio" name="mood" value="Не очень"> Не очень</label><label><input type="radio" name="mood" value="Трудно определить"> Трудно определить</label></div>
<label>Как ты оцениваешь свои силы сегодня?</label><div class="choices"><label><input type="radio" name="energy" value="Много сил" required> Много сил</label><label><input type="radio" name="energy" value="Обычные силы"> Обычные силы</label><label><input type="radio" name="energy" value="Устал(а)"> Устал(а)</label></div>
<label>Если сегодня будет трудно, есть ли рядом человек, к которому можно обратиться?</label><div class="choices"><label><input type="radio" name="support" value="Да" required> Да</label><label><input type="radio" name="support" value="Не уверен(а)"> Не уверен(а)</label><label><input type="radio" name="support" value="Нет"> Нет</label></div><button>Отправить ответы</button></form><p class="privacy">Ответы не являются диагностикой. Если тебе нужна помощь, обратись к взрослому, которому доверяешь, или к школьному психологу.</p>
<?php elseif (!$completed && $day['kind']==='support'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="save_response">
<div class="task"><h3>Практика «От переживаний к действиям»</h3><p>Подумай о небольшой трудности (не обязательно рассказывать о ней). Заполни три шага:</p><ol><li>Что я сейчас чувствую?</li><li>Что может немного облегчить ситуацию?</li><li>Какой первый шаг я могу сделать сегодня?</li></ol></div>
<label>Мой небольшой шаг сегодня</label><textarea name="action_step" maxlength="500" placeholder="Напиши свой шаг…"></textarea>
<label>К кому я могу обратиться за поддержкой?</label><textarea name="support_person" maxlength="200" placeholder="Имя или роль человека (необязательно)"></textarea>
<label>Как тебе Неделя психологии?</label><select name="rating" required><option value="">Выбери…</option><option>Очень понравилась</option><option>Понравилась</option><option>Нейтрально</option><option>Не очень понравилась</option></select>
<label>Что было полезным? Что хотелось бы изменить или добавить?</label><textarea name="feedback" maxlength="1000" placeholder="Твои идеи и пожелания (необязательно)"></textarea><button>Завершить Неделю психологии</button></form>
<p class="privacy">Если тебе нужна поддержка прямо сейчас, можно обратиться к школьному психологу или другому взрослому, которому ты доверяешь. Не оставляй здесь подробности, которые могут быть опасны для твоей приватности.</p>
<?php elseif (!$completed && $day['kind']==='day1'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="save_response">
<div class="task"><h3>Небольшое задание</h3><p>Заметь сегодня одну эмоцию, которую ты испытываешь. Попробуй назвать её и подумай, что помогло тебе почувствовать себя лучше.</p></div>
<label>Какую эмоцию ты сегодня заметил(а)?</label><select name="emotion_observed" required><option value="">Выбери…</option><option>Радость</option><option>Спокойствие</option><option>Интерес</option><option>Грусть</option><option>Злость</option><option>Тревога</option><option>Обида</option><option>Усталость</option><option>Другое / трудно определить</option></select>
<label>Что помогло или могло бы помочь почувствовать себя лучше?</label><textarea name="what_helped" maxlength="500" placeholder="Можно написать несколько слов…"></textarea><button>Сохранить задание</button></form>
<?php elseif (!$completed && $day['kind']==='reflection'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="save_response">
<div class="task"><h3>Итоговая рефлексия</h3><p>Подумай о прошедшей Неделе психологии. Не нужно писать что-то особенное — достаточно твоих собственных мыслей.</p></div>
<label>Что я понял(а) или заметил(а) о себе за эту неделю?</label><textarea name="week_reflection" maxlength="700" required placeholder="Мои мысли…"></textarea>
<label>Какая идея или задание было для меня полезным?</label><textarea name="useful_idea" maxlength="500" placeholder="Что запомнилось…"></textarea>
<label>Что я хотел(а) бы попробовать дальше?</label><textarea name="next_step" maxlength="500" placeholder="Мой следующий небольшой шаг…"></textarea><button>Завершить Неделю психологии</button></form>
<?php endif; ?>
<form method="post" style="margin-top:16px"><input type="hidden" name="csrf" value="<?=h($csrf)?>"><input type="hidden" name="action" value="logout"><button class="secondary">Выйти из личного доступа</button></form>
</div>
<?php endif; ?>
<div class="footer">Психологический кабинет МБОУ «СОШ № 1» · 23–27 ноября 2026</div>
</main></body></html>
