<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

psyspace_require_method('POST');
psyspace_check_same_origin();

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    psyspace_require_csrf_header();
    $input = psyspace_read_json();

    $fullName = trim((string)($input['full_name'] ?? ''));
    $bio = trim((string)($input['bio'] ?? ''));
    $clearAvatar = ($input['clear_avatar'] ?? false) === true;
    $avatarData = $input['avatar_data'] ?? null;

    if ($fullName === '' || psyspace_text_length($fullName) > 200 || psyspace_text_length($bio) > 1200) {
        psyspace_json(['ok' => false, 'error' => 'invalid_profile_data'], 400);
    }
    if ($avatarData !== null && (!is_string($avatarData) || strlen($avatarData) > 1800000)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_avatar'], 400);
    }

    $newAvatarPath = null;
    $oldAvatarPath = null;
    if (is_string($avatarData) && $avatarData !== '') {
        if (!preg_match('/^data:image\/jpeg;base64,([A-Za-z0-9+\/=]+)$/', $avatarData, $matches)) {
            psyspace_json(['ok' => false, 'error' => 'invalid_avatar'], 400);
        }
        $binary = base64_decode($matches[1], true);
        if ($binary === false || strlen($binary) > 1200000) {
            psyspace_json(['ok' => false, 'error' => 'invalid_avatar'], 400);
        }
        $imageInfo = @getimagesizefromstring($binary);
        if (
            !is_array($imageInfo)
            || ($imageInfo['mime'] ?? '') !== 'image/jpeg'
            || (int)($imageInfo[0] ?? 0) !== 512
            || (int)($imageInfo[1] ?? 0) !== 512
        ) {
            psyspace_json(['ok' => false, 'error' => 'invalid_avatar'], 400);
        }

        $avatarDirectory = dirname(__DIR__) . '/uploads/avatars';
        if (!is_dir($avatarDirectory) && !mkdir($avatarDirectory, 0755, true) && !is_dir($avatarDirectory)) {
            throw new RuntimeException('Avatar directory is unavailable.');
        }
        $fileName = 'user-' . (int)$user['id'] . '-' . bin2hex(random_bytes(16)) . '.jpg';
        $absolutePath = $avatarDirectory . '/' . $fileName;
        if (file_put_contents($absolutePath, $binary, LOCK_EX) === false) {
            throw new RuntimeException('Avatar could not be stored.');
        }
        $newAvatarPath = '/psyspace/uploads/avatars/' . $fileName;
    }

    $pdo->beginTransaction();
    $current = $pdo->prepare('SELECT avatar_path FROM users WHERE id = :id FOR UPDATE');
    $current->execute(['id' => (int)$user['id']]);
    $oldAvatarPath = $current->fetchColumn();
    $avatarPath = $newAvatarPath !== null ? $newAvatarPath : ($clearAvatar ? null : $oldAvatarPath);

    $update = $pdo->prepare(
        'UPDATE users
         SET full_name = :full_name, bio = :bio, avatar_path = :avatar_path
         WHERE id = :id'
    );
    $update->execute([
        'full_name' => $fullName,
        'bio' => $bio !== '' ? $bio : null,
        'avatar_path' => $avatarPath,
        'id' => (int)$user['id'],
    ]);
    $pdo->commit();

    if (
        ($newAvatarPath !== null || $clearAvatar)
        && is_string($oldAvatarPath)
        && preg_match('#^/psyspace/uploads/avatars/user-' . (int)$user['id'] . '-[a-f0-9]{32}\.jpg$#', $oldAvatarPath)
    ) {
        $oldAbsolutePath = dirname(__DIR__) . substr($oldAvatarPath, strlen('/psyspace'));
        if (is_file($oldAbsolutePath)) @unlink($oldAbsolutePath);
    }

    psyspace_json([
        'ok' => true,
        'user' => [
            'id' => (int)$user['id'],
            'login' => (string)$user['login'],
            'full_name' => $fullName,
            'bio' => $bio,
            'avatar_url' => is_string($avatarPath) && $avatarPath !== '' ? $avatarPath : null,
            'role' => (string)$user['role'],
        ],
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[PsySpace] Profile save failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
