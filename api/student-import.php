<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';


function psyspace_import_read_xlsx(string $path): array {
    if (!class_exists('ZipArchive') || !function_exists('simplexml_load_string')) {
        throw new RuntimeException('xlsx_not_supported');
    }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('invalid_xlsx');

    $readXml = static function (string $entry) use ($zip): SimpleXMLElement {
        $stat = $zip->statName($entry);
        if (!is_array($stat) || (int)($stat['size'] ?? 0) > 10485760) {
            throw new RuntimeException('invalid_xlsx');
        }
        $contents = $zip->getFromName($entry);
        if (!is_string($contents) || $contents === '') throw new RuntimeException('invalid_xlsx');
        $xml = simplexml_load_string($contents, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOBLANKS);
        if (!$xml instanceof SimpleXMLElement) throw new RuntimeException('invalid_xlsx');
        return $xml;
    };

    try {
        $mainNs = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $packageRelNs = 'http://schemas.openxmlformats.org/package/2006/relationships';

        $sheetEntry = 'xl/worksheets/sheet1.xml';
        if ($zip->locateName('xl/workbook.xml') !== false &&
            $zip->locateName('xl/_rels/workbook.xml.rels') !== false) {
            $workbook = $readXml('xl/workbook.xml');
            $workbook->registerXPathNamespace('a', $mainNs);
            $sheets = $workbook->xpath('//a:sheets/a:sheet');
            if (is_array($sheets) && isset($sheets[0])) {
                $attrs = $sheets[0]->attributes($relNs);
                $relationshipId = (string)($attrs['id'] ?? '');
                $relationships = $readXml('xl/_rels/workbook.xml.rels');
                $relationships->registerXPathNamespace('p', $packageRelNs);
                foreach (($relationships->xpath('//p:Relationship') ?: []) as $relationship) {
                    $ra = $relationship->attributes();
                    if ((string)($ra['Id'] ?? '') !== $relationshipId) continue;
                    $target = str_replace('\\', '/', (string)($ra['Target'] ?? ''));
                    $parts = [];
                    foreach (explode('/', (str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target)) as $part) {
                        if ($part === '' || $part === '.') continue;
                        if ($part === '..') array_pop($parts);
                        else $parts[] = $part;
                    }
                    $resolved = implode('/', $parts);
                    if ($resolved !== '') $sheetEntry = $resolved;
                    break;
                }
            }
        }

        $sharedStrings = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            $sharedXml = $readXml('xl/sharedStrings.xml');
            $sharedXml->registerXPathNamespace('a', $mainNs);
            foreach (($sharedXml->xpath('//a:si') ?: []) as $item) {
                $item->registerXPathNamespace('a', $mainNs);
                $pieces = [];
                foreach (($item->xpath('.//a:t') ?: []) as $textNode) $pieces[] = (string)$textNode;
                $sharedStrings[] = implode('', $pieces);
            }
        }

        $sheet = $readXml($sheetEntry);
        $sheet->registerXPathNamespace('a', $mainNs);
        $xmlRows = $sheet->xpath('//a:sheetData/a:row');
        if (!is_array($xmlRows) || count($xmlRows) < 1 || count($xmlRows) > 2001) {
            throw new RuntimeException('invalid_xlsx');
        }

        $rows = [];
        foreach ($xmlRows as $xmlRow) {
            $xmlRow->registerXPathNamespace('a', $mainNs);
            $cells = $xmlRow->xpath('./a:c');
            $row = [];
            foreach (($cells ?: []) as $cell) {
                $attrs = $cell->attributes();
                $reference = strtoupper((string)($attrs['r'] ?? ''));
                if (!preg_match('/^([A-Z]+)[0-9]+$/', $reference, $match)) continue;
                $column = 0;
                foreach (str_split($match[1]) as $letter) $column = $column * 26 + ord($letter) - 64;
                $column--;
                if ($column < 0 || $column > 99) throw new RuntimeException('invalid_xlsx');

                $type = (string)($attrs['t'] ?? '');
                $cellChildren = $cell->children($mainNs);
                $value = isset($cellChildren->v) ? (string)$cellChildren->v : '';
                if ($type === 's') {
                    $index = (int)$value;
                    $value = $sharedStrings[$index] ?? '';
                } elseif ($type === 'inlineStr') {
                    $inline = $cellChildren->is;
                    $inlinePieces = [];
                    if ($inline instanceof SimpleXMLElement) {
                        $inline->registerXPathNamespace('a', $mainNs);
                        foreach (($inline->xpath('.//a:t') ?: []) as $textNode) $inlinePieces[] = (string)$textNode;
                    }
                    $value = implode('', $inlinePieces);
                } elseif ($type === 'b') {
                    $value = $value === '1' ? 'Да' : 'Нет';
                }
                $row[$column] = $value;
            }
            if ($row) {
                $maxColumn = max(array_keys($row));
                if ($maxColumn > 99) throw new RuntimeException('invalid_xlsx');
                $rows[] = array_map(static fn(int $i): string => (string)($row[$i] ?? ''), range(0, $maxColumn));
            } else {
                $rows[] = [''];
            }
        }
        if (!$rows) throw new RuntimeException('invalid_xlsx');

        // Excel stores real date cells as serial numbers. Convert the birth-date column
        // to the textual date format already accepted by the existing CSV importer.
        $headerMap = [];
        foreach ($rows[0] as $index => $header) {
            $key = psyspace_import_header_key((string)$header);
            if (in_array($key, ['дата рождения', 'birth_date', 'birthdate'], true)) $headerMap['birth_date'] = $index;
        }
        if (isset($headerMap['birth_date'])) {
            $dateColumn = $headerMap['birth_date'];
            for ($i = 1, $count = count($rows); $i < $count; $i++) {
                $serial = trim((string)($rows[$i][$dateColumn] ?? ''));
                if ($serial !== '' && is_numeric($serial) && (float)$serial >= 1 && (float)$serial <= 100000) {
                    $days = (int)floor((float)$serial);
                    $date = (new DateTimeImmutable('1899-12-30'))->modify('+' . $days . ' days');
                    $rows[$i][$dateColumn] = $date->format('d.m.Y');
                }
            }
        }
        return $rows;
    } finally {
        $zip->close();
    }
}


function psyspace_import_header_key(string $header): string {
    $header = trim($header);
    if (function_exists('mb_strtolower')) {
        $header = mb_strtolower($header, 'UTF-8');
    } else {
        $upper = ['А','Б','В','Г','Д','Е','Ё','Ж','З','И','Й','К','Л','М','Н','О','П','Р','С','Т','У','Ф','Х','Ц','Ч','Ш','Щ','Ъ','Ы','Ь','Э','Ю','Я'];
        $lower = ['а','б','в','г','д','е','ё','ж','з','и','й','к','л','м','н','о','п','р','с','т','у','ф','х','ц','ч','ш','щ','ъ','ы','ь','э','ю','я'];
        $header = strtr($header, array_combine($upper, $lower));
    }
    $normalized = preg_replace('/\\s+/u', ' ', $header);
    return is_string($normalized) ? $normalized : $header;
}

function psyspace_import_name_key(string $name): string {
    $name = trim($name);
    if (function_exists('mb_strtolower')) $name = mb_strtolower($name, 'UTF-8');
    else $name = strtolower($name);
    $name = str_replace('ё', 'е', $name);
    $normalized = preg_replace('/\\s+/u', ' ', $name);
    return is_string($normalized) ? $normalized : $name;
}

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
    $extension = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
        !is_uploaded_file((string)$file['tmp_name']) ||
        (int)$file['size'] < 1 || (int)$file['size'] > 5242880 ||
        !in_array($extension, ['csv', 'xlsx'], true)) {
        psyspace_json(['ok' => false, 'error' => 'invalid_file'], 400);
    }

    $stream = fopen('php://temp', 'r+');
    if ($stream === false) throw new RuntimeException('Cannot open import stream.');
    if ($extension === 'xlsx') {
        try {
            $xlsxRows = psyspace_import_read_xlsx((string)$file['tmp_name']);
        } catch (RuntimeException $xlsxError) {
            fclose($stream);
            psyspace_json(['ok' => false, 'error' => $xlsxError->getMessage() === 'xlsx_not_supported' ? 'xlsx_not_supported' : 'invalid_xlsx'], 400);
        }
        foreach ($xlsxRows as $xlsxRow) fputcsv($stream, $xlsxRow, ',', '"', '\\');
        $delimiter = ',';
    } else {
        $raw = file_get_contents((string)$file['tmp_name']);
        if ($raw === false || $raw === '') {
            fclose($stream);
            psyspace_json(['ok' => false, 'error' => 'empty_file'], 400);
        }
        if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
        if (!preg_match('//u', $raw)) {
            if (!function_exists('iconv')) {
                fclose($stream);
                psyspace_json(['ok' => false, 'error' => 'encoding_not_supported'], 400);
            }
            $converted = iconv('Windows-1251', 'UTF-8//IGNORE', $raw);
            if ($converted === false || !preg_match('//u', $converted)) {
                fclose($stream);
                psyspace_json(['ok' => false, 'error' => 'invalid_encoding'], 400);
            }
            $raw = $converted;
        }
        $firstLine = strtok($raw, "\r\n");
        $delimiter = substr_count((string)$firstLine, ';') >= substr_count((string)$firstLine, ',') ? ';' : ',';
        fwrite($stream, $raw);
    }
    rewind($stream);
    $headers = fgetcsv($stream, 0, $delimiter);
    if (!is_array($headers)) {
        fclose($stream);
        psyspace_json(['ok' => false, 'error' => 'invalid_csv'], 400);
    }

    $map = [];
    foreach ($headers as $index => $header) {
        $key = psyspace_import_header_key((string)$header);
        if (in_array($key, ['фио', 'ф.и.о.', 'фио учащегося', 'имя на экране', 'display_name', 'name'], true)) $map['display_name'] = $index;
        if (in_array($key, ['дата рождения', 'birth_date', 'birthdate'], true)) $map['birth_date'] = $index;
        if (in_array($key, ['пол', 'gender'], true)) $map['gender'] = $index;
        if (in_array($key, ['заметки', 'notes'], true)) $map['notes'] = $index;
        if (in_array($key, ['домашний телефон', 'телефон', 'home_phone', 'phone'], true)) $map['home_phone'] = $index;
    }
    if (!isset($map['display_name'])) {
        fclose($stream);
        psyspace_json(['ok' => false, 'error' => 'name_column_required'], 400);
    }

    $total = 0;
    $added = 0;
    $matched = 0;
    $skipped = 0;
    $errors = 0;
    $seenKeys = [];
    $matchedExistingIds = [];
    $addedNames = [];
    $pdo->beginTransaction();

    $classLock = $pdo->prepare('SELECT id FROM classes WHERE id = :id AND is_active = 1 FOR UPDATE');
    $classLock->execute(['id' => (int)$classId]);
    if (!$classLock->fetchColumn()) {
        $pdo->rollBack();
        fclose($stream);
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }

    // Existing active students are indexed by normalized full name. The CSV is the
    // authoritative roster: after full validation, unmatched existing students are archived.
    $rosterStmt = $pdo->prepare(
        'SELECT s.id, s.display_name, s.birth_date
         FROM students s
         INNER JOIN student_class_history h ON h.student_id = s.id AND h.end_date IS NULL
         WHERE s.is_active = 1 AND h.class_id = :class_id
         ORDER BY s.display_name'
    );
    $rosterStmt->execute(['class_id' => (int)$classId]);
    $existingByName = [];
    $originalRoster = [];
    foreach ($rosterStmt->fetchAll() as $student) {
        $key = psyspace_import_name_key((string)$student['display_name']);
        $existingByName[$key][] = $student;
        $originalRoster[(int)$student['id']] = (string)$student['display_name'];
    }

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
        $nameKey = psyspace_import_name_key($name);
        if ($nameKey === '') {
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

        if (isset($seenKeys[$nameKey])) {
            // Duplicate names in one CSV are ambiguous: reject the whole import.
            $errors++;
            continue;
        }
        $seenKeys[$nameKey] = true;

        if (isset($existingByName[$nameKey])) {
            $candidates = $existingByName[$nameKey];
            if (count($candidates) > 1 && $birthDate !== null) {
                $sameBirthDate = array_values(array_filter(
                    $candidates,
                    static fn(array $candidate): bool => (string)($candidate['birth_date'] ?? '') === $birthDate
                ));
                if (count($sameBirthDate) === 1) {
                    $matched++;
                    $matchedExistingIds[(int)$sameBirthDate[0]['id']] = true;
                } else {
                    // Ambiguous same-name records are not silently duplicated or merged.
                    $errors++;
                }
            } elseif (count($candidates) === 1) {
                $candidate = $candidates[0];
                if ($birthDate !== null && (string)($candidate['birth_date'] ?? '') !== $birthDate) {
                    $errors++;
                } else {
                    $matched++;
                    $matchedExistingIds[(int)$candidate['id']] = true;
                }
            } else {
                $errors++;
            }
            continue;
        }

        $gender = isset($map['gender']) ? trim((string)($row[$map['gender']] ?? '')) : '';
        if ($gender === '') $gender = 'Не указан';
        if (!in_array($gender, ['М', 'Ж', 'Не указан'], true)) {
            $gender = in_array($gender, ['мужской', 'Мужской', 'МУЖСКОЙ'], true)
                ? 'М'
                : (in_array($gender, ['женский', 'Женский', 'ЖЕНСКИЙ'], true) ? 'Ж' : 'Не указан');
        }
        $notes = isset($map['notes']) ? trim((string)($row[$map['notes']] ?? '')) : '';
        $homePhone = isset($map['home_phone']) ? trim((string)($row[$map['home_phone']] ?? '')) : '';
        if (psyspace_text_length($homePhone) > 100 || psyspace_text_length($notes) > 10000) {
            $errors++;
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
        $addedNames[] = $name;
        $existingByName[$nameKey][] = [
            'id' => $studentId,
            'display_name' => $name,
            'birth_date' => $birthDate
        ];
    }
    fclose($stream);

    // Never change the roster when the file is empty or contains invalid/ambiguous rows.
    // The transaction also rolls back any students inserted while parsing this CSV.
    if ($total < 1 || $errors > 0) {
        $pdo->rollBack();
        psyspace_json([
            'ok' => false,
            'error' => $total < 1 ? 'empty_roster' : 'invalid_roster',
            'total_rows' => $total,
            'error_rows' => $errors,
            'message' => 'Состав класса не изменён: исправьте файл и загрузите его повторно.'
        ], 422);
    }

    // Archive, rather than delete, every previously active student not matched to a row.
    // Student records, contacts, test answers, sociometry choices and PIN history remain intact.
    $archiveStudent = $pdo->prepare(
        'UPDATE students SET is_active = 0 WHERE id = :id AND is_active = 1'
    );
    $closeClassHistory = $pdo->prepare(
        'UPDATE student_class_history
         SET end_date = CURRENT_DATE()
         WHERE student_id = :student_id AND class_id = :class_id AND end_date IS NULL'
    );
    $archivedNames = [];
    foreach ($originalRoster as $studentId => $displayName) {
        if (isset($matchedExistingIds[$studentId])) continue;
        $archiveStudent->execute(['id' => $studentId]);
        $closeClassHistory->execute([
            'student_id' => $studentId,
            'class_id' => (int)$classId
        ]);
        if ($archiveStudent->rowCount() > 0) $archivedNames[] = $displayName;
    }

    $log = $pdo->prepare(
        'INSERT INTO import_logs (user_id, source_name, total_rows, added_rows, updated_rows, skipped_rows, error_rows)
         VALUES (:user_id, :source_name, :total_rows, :added_rows, 0, :skipped_rows, :error_rows)'
    );
    $log->execute([
        'user_id' => (int)$user['id'],
        'source_name' => $extension === 'xlsx' ? 'Excel XLSX roster update' : 'CSV roster update',
        'total_rows' => $total,
        'added_rows' => $added,
        'skipped_rows' => $skipped + $matched,
        'error_rows' => $errors
    ]);
    psyspace_audit($pdo, $user, 'students.roster.update', 'class', (int)$classId);
    $pdo->commit();

    psyspace_json([
        'ok' => true,
        'total_rows' => $total,
        'added_rows' => $added,
        'matched_rows' => $matched,
        'skipped_rows' => $skipped,
        'added_students' => $addedNames,
        'error_rows' => $errors,
        'removed_rows' => count($archivedNames),
        'archived_rows' => count($archivedNames),
        'archived_students' => $archivedNames,
        'ongoing_sessions_untouched' => true
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Student import failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
