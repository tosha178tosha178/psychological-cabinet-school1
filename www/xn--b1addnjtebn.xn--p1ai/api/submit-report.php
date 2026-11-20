<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const MAX_REPORT_PHOTO_SIZE = 50 * 1024 * 1024;
const MAX_REPORT_MESSAGE_LENGTH = 3000;

function reportRespond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function reportPostValue(array $names): string
{
    foreach ($names as $name) {
        if (isset($_POST[$name]) && is_scalar($_POST[$name])) {
            return trim((string) $_POST[$name]);
        }
    }
    return '';
}

function reportUuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    reportRespond(405, ['success' => false, 'error' => 'method_not_allowed', 'message' => 'Используйте POST.']);
}

// Простая ловушка для автоматических ботов.
if (reportPostValue(['website', 'homepage']) !== '') {
    reportRespond(200, ['success' => true, 'message' => 'Сообщение принято.']);
}

$treeId = reportPostValue(['tree_id', 'treeId']);
$category = reportPostValue(['category']);
$message = reportPostValue(['message', 'description']);

$categories = [
    'disease' => 'Болезнь или грибок',
    'pests' => 'Вредители',
    'trunk_damage' => 'Повреждение ствола или ветвей',
    'dangerous' => 'Возможная опасность для людей',
    'drying' => 'Дерево засыхает',
    'other' => 'Другая проблема',
];

if ($treeId === '' || mb_strlen($treeId, 'UTF-8') > 255) {
    reportRespond(400, ['success' => false, 'error' => 'invalid_tree_id', 'message' => 'Не удалось определить дерево. Обновите страницу и попробуйте снова.']);
}
if (!isset($categories[$category])) {
    reportRespond(400, ['success' => false, 'error' => 'invalid_category', 'message' => 'Выберите категорию проблемы.']);
}
if ($message === '') {
    reportRespond(400, ['success' => false, 'error' => 'message_required', 'message' => 'Опишите, пожалуйста, проблему.']);
}
if (mb_strlen($message, 'UTF-8') > MAX_REPORT_MESSAGE_LENGTH) {
    reportRespond(400, ['success' => false, 'error' => 'message_too_long', 'message' => 'Описание не должно превышать 3000 символов.']);
}
if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $message) === 1) {
    reportRespond(400, ['success' => false, 'error' => 'invalid_message', 'message' => 'В описании есть недопустимые символы.']);
}

$configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    error_log('ARBR report API: database configuration unavailable.');
    reportRespond(500, ['success' => false, 'error' => 'server_configuration_error', 'message' => 'Сервис временно недоступен.']);
}

$uploadedPath = null;
$pdo = null;
$transactionStarted = false;

try {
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
    $pdo = new PDO($dsn, (string) $config['username'], (string) $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // Доверяем данным дерева только из БД, а не из полей браузера.
    $treeStatement = $pdo->prepare("SELECT id, title, description, latitude, longitude, tree_type FROM trees WHERE id = :id AND status = 'approved' LIMIT 1");
    $treeStatement->execute(['id' => $treeId]);
    $tree = $treeStatement->fetch();
    if (!$tree) {
        reportRespond(404, ['success' => false, 'error' => 'tree_not_found', 'message' => 'Это дерево не найдено среди опубликованных. Обновите карту.']);
    }

    $photoRelativePath = null;
    $photo = $_FILES['photo'] ?? $_FILES['file'] ?? null;
    if (is_array($photo) && (int) ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $uploadError = (int) ($photo['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
                reportRespond(413, ['success' => false, 'error' => 'photo_too_large', 'message' => 'Фотография превышает допустимый лимит сервера.']);
            }
            reportRespond(400, ['success' => false, 'error' => 'photo_upload_failed', 'message' => 'Не удалось загрузить фотографию.']);
        }

        $tmpPath = (string) ($photo['tmp_name'] ?? '');
        $fileSize = (int) ($photo['size'] ?? 0);
        if ($tmpPath === '' || !is_uploaded_file($tmpPath) || $fileSize <= 0 || $fileSize > MAX_REPORT_PHOTO_SIZE) {
            reportRespond(400, ['success' => false, 'error' => 'invalid_photo', 'message' => 'Проверьте файл фотографии.']);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmpPath);
        $allowedTypes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($allowedTypes[$mime]) || @getimagesize($tmpPath) === false) {
            reportRespond(400, ['success' => false, 'error' => 'unsupported_photo_type', 'message' => 'Допустимы только изображения JPEG, PNG и WebP.']);
        }

        $uploadDirectory = dirname(__DIR__) . '/tree-photos/reports';
        if (!is_dir($uploadDirectory) && !@mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            error_log('ARBR report API: unable to create report photo directory.');
            reportRespond(500, ['success' => false, 'error' => 'photo_storage_unavailable', 'message' => 'Не удалось подготовить хранилище фотографий.']);
        }
        if (!is_writable($uploadDirectory)) {
            error_log('ARBR report API: report photo directory is not writable.');
            reportRespond(500, ['success' => false, 'error' => 'photo_storage_unavailable', 'message' => 'Хранилище фотографий временно недоступно.']);
        }

        $fileName = gmdate('YmdHis') . '-' . bin2hex(random_bytes(16)) . '.' . $allowedTypes[$mime];
        $uploadedPath = $uploadDirectory . '/' . $fileName;
        if (!move_uploaded_file($tmpPath, $uploadedPath)) {
            $uploadedPath = null;
            reportRespond(500, ['success' => false, 'error' => 'photo_save_failed', 'message' => 'Не удалось сохранить фотографию.']);
        }
        $photoRelativePath = 'reports/' . $fileName;
    } elseif ($photo !== null && !is_array($photo)) {
        reportRespond(400, ['success' => false, 'error' => 'invalid_photo_upload', 'message' => 'Некорректный файл фотографии.']);
    }

    $reportId = reportUuid();
    $pdo->beginTransaction();
    $transactionStarted = true;
    $insert = $pdo->prepare("INSERT INTO tree_reports (id, tree_id, tree_title, tree_type, latitude, longitude, category, message, photo_url, status, admin_note, created_at, reviewed_at, reviewed_by) VALUES (:id, :tree_id, :tree_title, :tree_type, :latitude, :longitude, :category, :message, :photo_url, 'new', '', CURRENT_TIMESTAMP(3), NULL, NULL)");
    $insert->execute([
        'id' => $reportId,
        'tree_id' => (string) $tree['id'],
        'tree_title' => (string) $tree['title'],
        'tree_type' => (string) ($tree['tree_type'] ?? 'Не указан'),
        'latitude' => $tree['latitude'] !== null ? (float) $tree['latitude'] : null,
        'longitude' => $tree['longitude'] !== null ? (float) $tree['longitude'] : null,
        'category' => $category,
        'message' => $message,
        'photo_url' => $photoRelativePath,
    ]);
    $pdo->commit();
    $transactionStarted = false;

    reportRespond(201, [
        'success' => true,
        'message' => 'Сообщение о проблеме принято.',
        'report_id' => $reportId,
        'tree_id' => (string) $tree['id'],
        'has_report' => true,
    ]);
} catch (Throwable $error) {
    if ($pdo instanceof PDO && $transactionStarted && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (is_string($uploadedPath) && is_file($uploadedPath)) {
        @unlink($uploadedPath);
    }
    error_log('ARBR submit report API error: ' . $error->getMessage());
    reportRespond(500, ['success' => false, 'error' => 'server_error', 'message' => 'Не удалось сохранить сообщение. Попробуйте позже.']);
}
