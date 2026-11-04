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
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'students.create');
    psyspace_require_permission($pdo, $user, 'imports.run');

    $classId = filter_var($_POST['class_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$classId || $classId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
    psyspace_require_class_access($pdo, $user, (int)$classId);

    if (!isset($_FILES['csv_file']) || !is_array($_FILES['csv_file'])) {
        psyspace_json(['ok' => false, 'error' => 'file_required'], 400);
    }
    $file = $_FILES['csv_file'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
        !is_uploaded_file((string)$file['tmp_name']) ||
        (int)$file['size'] < 1 || (int)$file['size'] > 5242880 ||
        strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'csv') {
        psyspace_json(['ok' => false, 'error' => 'invalid_file'], 400);
    }

    $raw = file_get_contents((string)$file['tmp_name']);
    if ($raw === false || $raw === '') psyspace_json(['ok' => false, 'error' => 'empty_file'], 400);
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
    if (!preg_match('//u', $raw)) {
        if (!function_exists('iconv')) psyspace_json(['ok' => false, 'error' => 'encoding_not_supported'], 400);
        $converted = iconv('Windows-1251', 'UTF-8//IGNORE', $raw);
        if ($converted === false || !preg_match('//u', $converted)) psyspace_json(['ok' => false, 'error' => 'invalid_encoding'], 400);
        $raw = $converted;
    }

    $firstLine = strtok($raw, "\r\n");
    $delimiter = substr_count((string)$firstLine, ';') >= substr_count((string)$firstLine, ',') ? ';' : ',';
    $stream = fopen('php://temp', 'r+');
    if ($stream === false) throw new RuntimeException('Cannot open CSV stream.');
    fwrite($stream, $raw);
    rewind($stream);
    $headers = fgetcsv($stream, 0, $delimiter);
    if (!is_array($headers)) psyspace_json(['ok' => false, 'error' => 'invalid_csv'], 400);

    $map = [];
    foreach ($headers as $index => $header) {
        $key = strtolower(trim((string)$header));
        $key = preg_replace('/\s+/u', ' ', $key);
        if (in_array($key, ['фио', 'ФИО', 'ф.и.о.', 'Ф.И.О.', 'фио учащегося', 'ФИО учащегося', 'имя на экране', 'Имя на экране', 'display_name', 'name'], true)) $map['display_name'] = $index;
        if (in_array($key, ['дата рождения', 'Дата рождения', 'ДАТА РОЖДЕНИЯ', 'birth_date', 'birthdate'], true)) $map['birth_date'] = $index;
        if (in_array($key, ['пол', 'Пол', 'ПОЛ', 'gender'], true)) $map['gender'] = $index;
        if (in_array($key, ['заметки', 'Заметки', 'ЗАМЕТКИ', 'notes'], true)) $map['notes'] = $index;
        if (in_array($key, ['домашний телефон', 'телефон', 'home_phone', 'phone'], true)) $map['home_phone'] = $index;
    }
    if (!isset($map['display_name'])) psyspace_json(['ok' => false, 'error' => 'name_column_required'], 400);

    $total = 0;
    $added = 0;
    $skipped = 0;
    $errors = 0;
    $pdo->beginTransaction();
    $classLock = $pdo->prepare('SELECT id FROM classes WHERE id = :id AND is_active = 1 FOR UPDATE');
    $classLock->execute(['id' => (int)$classId]);
    if (!$classLock->fetchColumn()) {
        $pdo->rollBack();
        fclose($stream);
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    $duplicate = $pdo->prepare(
        'SELECT 1
         FROM students s
         INNER JOIN student_class_history h ON h.student_id = s.id AND h.end_date IS NULL
         WHERE s.is_active = 1 AND h.class_id = :class_id
           AND s.display_name = :display_name
           AND ((s.birth_date IS NULL AND :birth_date_null IS NULL) OR s.birth_date = :birth_date_match)
         LIMIT 1'
    );
    $insertStudent = $pdo->prepare(
        'INSERT INTO students (display_name, birth_date, gender, is_active, notes)
         VALUES (:display_name, :birth_date, :gender, 1, :notes)'
    );
    $insertHistory = $pdo->prepare(
        'INSERT INTO student_class_history (student_id, class_id, start_date, end_date)
         VALUES (:student_id, :class_id, CURRENT_DATE(), NULL)'
    );
    $insertContact = $pdo->prepare(
        'INSERT INTO student_contacts (student_id, contact_type, contact_value)
         VALUES (:student_id, \'home_phone\', :contact_value)'
    );

    while (($row = fgetcsv($stream, 0, $delimiter)) !== false) {
        if ($row === [null] || (count($row) === 1 && trim((string)$row[0]) === '')) {
            $skipped++;
            continue;
        }
        $total++;
        if ($total > 2000) {
            $pdo->rollBack();
            fclose($stream);
            psyspace_json(['ok' => false, 'error' => 'too_many_rows'], 413);
        }
        $name = trim((string)($row[$map['display_name']] ?? ''));
        if ($name === '' || psyspace_text_length($name) > 200) {
            $errors++;
            continue;
        }
        $birthDate = isset($map['birth_date']) ? trim((string)($row[$map['birth_date']] ?? '')) : '';
        if ($birthDate !== '') {
            $date = DateTime::createFromFormat('!d.m.Y', $birthDate);
            if (!$date || $date->format('d.m.Y') !== $birthDate) {
                $date = DateTime::createFromFormat('!Y-m-d', $birthDate);
                if ($date && $date->format('Y-m-d') !== $birthDate) $date = false;
            }
            if (!$date) {
                $errors++;
                continue;
            }
            $birthDate = $date->format('Y-m-d');
        } else {
            $birthDate = null;
        }
        $gender = isset($map['gender']) ? trim((string)($row[$map['gender']] ?? '')) : '';
        if ($gender === '') $gender = 'Не указан';
        if (!in_array($gender, ['М', 'Ж', 'Не указан'], true)) {
            $gender = in_array($gender, ['мужской', 'Мужской', 'МУЖСКОЙ'], true) ? 'М' : (in_array($gender, ['женский', 'Женский', 'ЖЕНСКИЙ'], true) ? 'Ж' : 'Не указан');
        }
        $notes = isset($map['notes']) ? trim((string)($row[$map['notes']] ?? '')) : '';
        $homePhone = isset($map['home_phone']) ? trim((string)($row[$map['home_phone']] ?? '')) : '';
        if (psyspace_text_length($homePhone) > 100) {
            $errors++;
            continue;
        }
        if (psyspace_text_length($notes) > 10000) {
            $errors++;
            continue;
        }

        $duplicate->execute([
            'class_id' => (int)$classId,
            'display_name' => $name,
            'birth_date_null' => $birthDate,
            'birth_date_match' => $birthDate
        ]);
        if ($duplicate->fetchColumn()) {
            $skipped++;
            continue;
        }

        $insertStudent->execute([
            'display_name' => $name,
            'birth_date' => $birthDate,
            'gender' => $gender,
            'notes' => $notes !== '' ? $notes : null
        ]);
        $studentId = (int)$pdo->lastInsertId();
        $insertHistory->execute(['student_id' => $studentId, 'class_id' => (int)$classId]);
        if ($homePhone !== '') {
            $insertContact->execute(['student_id' => $studentId, 'contact_value' => $homePhone]);
        }
        $added++;
    }
    fclose($stream);

    $log = $pdo->prepare(
        'INSERT INTO import_logs (user_id, source_name, total_rows, added_rows, updated_rows, skipped_rows, error_rows)
         VALUES (:user_id, :source_name, :total_rows, :added_rows, 0, :skipped_rows, :error_rows)'
    );
    $log->execute([
        'user_id' => (int)$user['id'],
        'source_name' => 'CSV import',
        'total_rows' => $total,
        'added_rows' => $added,
        'skipped_rows' => $skipped,
        'error_rows' => $errors
    ]);
    psyspace_audit($pdo, $user, 'students.import', 'class', (int)$classId);
    $pdo->commit();
    psyspace_json([
        'ok' => true,
        'total_rows' => $total,
        'added_rows' => $added,
        'skipped_rows' => $skipped,
        'error_rows' => $errors
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Student import failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
