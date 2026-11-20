<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const MAX_PHOTO_SIZE = 50 * 1024 * 1024;
const MAX_CONTACT_LENGTH = 200;

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function getPostValue(array $names): string
{
    foreach ($names as $name) {
        if (isset($_POST[$name]) && is_scalar($_POST[$name])) {
            return trim((string) $_POST[$name]);
        }
    }
    return '';
}

function makeUuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);

    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12)
    );
}

/** True when the input looks like a phone number rather than a URL or other contact. */
function isPhoneLike(string $value): bool
{
    $value = trim($value);
    return $value !== '' && preg_match('/^[+0-9()\s.-]+$/u', $value) === 1;
}

/** Format a valid Russian 10/11-digit phone number as +7 (XXX)-XXX-XX-XX. */
function formatRussianPhone(string $value): ?string
{
    $digits = preg_replace('/\D/u', '', $value);
    if (!is_string($digits)) {
        return null;
    }

    if (strlen($digits) === 10) {
        $digits = '7' . $digits;
    } elseif (strlen($digits) === 11 && $digits[0] === '8') {
        $digits = '7' . substr($digits, 1);
    } elseif (strlen($digits) !== 11 || $digits[0] !== '7') {
        return null;
    }

    return sprintf(
        '+7 (%s)-%s-%s-%s',
        substr($digits, 1, 3),
        substr($digits, 4, 3),
        substr($digits, 7, 2),
        substr($digits, 9, 2)
    );
}

/**
 * Validate and classify the supplied contact without requiring Telegram.
 * Returns [normalized contact, Telegram handle or null, error message or null].
 */
function normalizeContact(string $raw): array
{
    $contact = trim($raw);

    if ($contact === '') {
        return ['', null, 'Укажите способ связи: Telegram, телефон, email или ссылку на профиль.'];
    }
    if (mb_strlen($contact, 'UTF-8') > MAX_CONTACT_LENGTH) {
        return ['', null, 'Способ связи должен быть не длиннее 200 символов.'];
    }
    if (preg_match('/[\r\n\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $contact) === 1) {
        return ['', null, 'Проверьте способ связи: он содержит недопустимые символы.'];
    }

    // A bare Telegram username (with or without @) is stored in the Telegram fields.
    $telegramCandidate = ltrim($contact, '@');
    if (
        preg_match('/^@?[A-Za-z0-9_]{5,32}$/', $contact) === 1
        && preg_match('/^[A-Za-z0-9_]{5,32}$/', $telegramCandidate) === 1
    ) {
        $handle = '@' . $telegramCandidate;
        return [$handle, $handle, null];
    }

    // Format Russian phone numbers, but do not mistake a 10-digit string for a Telegram username.
    if (isPhoneLike($contact)) {
        $digits = preg_replace('/\D/u', '', $contact);
        if (is_string($digits) && in_array(strlen($digits), [10, 11], true)) {
            $formatted = formatRussianPhone($contact);
            if ($formatted === null) {
                return ['', null, 'Укажите российский номер: 10 цифр либо 11 цифр с кодом 7 или 8.'];
            }
            return [$formatted, null, null];
        }

        return ['', null, 'Проверьте номер телефона: укажите 10 цифр или 11 цифр с кодом 7 или 8.'];
    }

    // Email, VK links, and other contact links/text are accepted as contact details.
    return [$contact, null, null];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['success' => false, 'error' => 'method_not_allowed']);
}

// Honeypot field for simple automated bots.
if (getPostValue(['website', 'homepage']) !== '') {
    respond(200, [
        'success' => true,
        'message' => 'Заявка принята на проверку.'
    ]);
}

$title = getPostValue(['title', 'name']);
$species = getPostValue(['species', 'tree_type', 'treeType']);
$description = getPostValue(['description']);
// Prefer the generic contact field sent by the current form. Older field names remain supported.
$contactRaw = getPostValue(['contact', 'telegram_username', 'telegram', 'telegram_handle', 'username']);
$latitudeRaw = getPostValue(['latitude', 'lat']);
$longitudeRaw = getPostValue(['longitude', 'lng', 'lon']);

if (
    $title === ''
    || $species === ''
    || $description === ''
    || $contactRaw === ''
    || $latitudeRaw === ''
    || $longitudeRaw === ''
) {
    respond(400, [
        'success' => false,
        'error' => 'required_fields_missing',
        'message' => 'Заполните название, вид дерева, описание, способ связи и координаты.'
    ]);
}

if (
    mb_strlen($title, 'UTF-8') > 255
    || mb_strlen($species, 'UTF-8') > 255
    || mb_strlen($description, 'UTF-8') > 5000
) {
    respond(400, [
        'success' => false,
        'error' => 'field_too_long',
        'message' => 'Проверьте длину названия, вида дерева и описания.'
    ]);
}

[$contact, $telegramHandle, $contactError] = normalizeContact($contactRaw);
if ($contactError !== null) {
    respond(400, [
        'success' => false,
        'error' => 'invalid_contact',
        'message' => $contactError
    ]);
}

if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
    respond(400, [
        'success' => false,
        'error' => 'invalid_coordinates',
        'message' => 'Проверьте координаты дерева.'
    ]);
}

$latitude = (float) $latitudeRaw;
$longitude = (float) $longitudeRaw;
if (
    !is_finite($latitude)
    || !is_finite($longitude)
    || $latitude < -90
    || $latitude > 90
    || $longitude < -180
    || $longitude > 180
) {
    respond(400, [
        'success' => false,
        'error' => 'coordinates_out_of_range',
        'message' => 'Координаты находятся вне допустимого диапазона.'
    ]);
}

// Database configuration lives outside the public website directory.
$configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    error_log('ARBR submit API: configuration unavailable.');
    respond(500, [
        'success' => false,
        'error' => 'server_configuration_error'
    ]);
}

$uploadedPath = null;
$photoRelativePath = null;
$transactionStarted = false;
$pdo = null;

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
    $pdo = new PDO(
        $dsn,
        (string) $config['username'],
        (string) $config['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    // Photo is optional.
    $photo = $_FILES['photo'] ?? $_FILES['file'] ?? null;
    if (is_array($photo) && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $uploadError = (int) ($photo['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
                respond(413, [
                    'success' => false,
                    'error' => 'photo_too_large',
                    'message' => 'Размер фотографии превышает допустимый лимит сервера.'
                ]);
            }
            respond(400, [
                'success' => false,
                'error' => 'photo_upload_failed',
                'message' => 'Не удалось загрузить фотографию.'
            ]);
        }

        $tmpPath = (string) ($photo['tmp_name'] ?? '');
        $fileSize = (int) ($photo['size'] ?? 0);
        if (
            $tmpPath === ''
            || !is_uploaded_file($tmpPath)
            || $fileSize <= 0
            || $fileSize > MAX_PHOTO_SIZE
        ) {
            respond(400, ['success' => false, 'error' => 'invalid_photo']);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmpPath);
        $allowedTypes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($allowedTypes[$mime])) {
            respond(400, [
                'success' => false,
                'error' => 'unsupported_photo_type',
                'message' => 'Допустимы только JPEG, PNG и WebP.'
            ]);
        }
        if (@getimagesize($tmpPath) === false) {
            respond(400, ['success' => false, 'error' => 'invalid_image']);
        }

        $uploadDirectory = dirname(__DIR__) . '/tree-photos/submissions';
        if (!is_dir($uploadDirectory) || !is_writable($uploadDirectory)) {
            error_log('ARBR submit API: photo directory unavailable.');
            respond(500, [
                'success' => false,
                'error' => 'photo_storage_unavailable'
            ]);
        }

        $fileName = gmdate('YmdHis') . '-' . bin2hex(random_bytes(16)) . '.' . $allowedTypes[$mime];
        $uploadedPath = $uploadDirectory . '/' . $fileName;
        if (!move_uploaded_file($tmpPath, $uploadedPath)) {
            $uploadedPath = null;
            respond(500, [
                'success' => false,
                'error' => 'photo_save_failed'
            ]);
        }
        $photoRelativePath = 'submissions/' . $fileName;
    } elseif ($photo !== null && !is_array($photo)) {
        respond(400, ['success' => false, 'error' => 'invalid_photo_upload']);
    }

    $treeId = makeUuid();
    $submitterId = makeUuid();
    $fullDescription = 'Вид дерева: ' . $species . "\n\n" . $description;

    $pdo->beginTransaction();
    $transactionStarted = true;

    $submitterStatement = $pdo->prepare("
        INSERT INTO arbr_submitters (
            id,
            username,
            telegram_handle,
            contact
        ) VALUES (
            :id,
            :username,
            :telegram_handle,
            :contact
        )
    ");

    // Preserve the generic contact separately. Telegram columns are populated only for Telegram usernames.
    $submitterUsername = $telegramHandle ?? 'Участник';
    $submitterStatement->execute([
        'id' => $submitterId,
        'username' => $submitterUsername,
        'telegram_handle' => $telegramHandle,
        'contact' => $contact,
    ]);

    $treeStatement = $pdo->prepare("
        INSERT INTO trees (
            id,
            title,
            description,
            latitude,
            longitude,
            photo_url,
            status,
            created_by,
            created_at,
            submitter_id,
            tree_type
        ) VALUES (
            :id,
            :title,
            :description,
            :latitude,
            :longitude,
            :photo_url,
            'pending',
            NULL,
            CURRENT_TIMESTAMP(3),
            :submitter_id,
            :tree_type
        )
    ");
    $treeStatement->execute([
        'id' => $treeId,
        'title' => $title,
        'description' => $fullDescription,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'photo_url' => $photoRelativePath,
        'submitter_id' => $submitterId,
        'tree_type' => $species,
    ]);

    $pdo->commit();
    $transactionStarted = false;

    respond(201, [
        'success' => true,
        'message' => 'Заявка принята и ожидает проверки модератором.',
        'tree_id' => $treeId,
        'status' => 'pending'
    ]);
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $transactionStarted && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($uploadedPath !== null && is_file($uploadedPath)) {
        @unlink($uploadedPath);
    }
    error_log('ARBR submit API error: ' . $e->getMessage());
    respond(500, [
        'success' => false,
        'error' => 'internal_server_error',
        'message' => 'Не удалось сохранить заявку. Попробуйте позже.'
    ]);
}
