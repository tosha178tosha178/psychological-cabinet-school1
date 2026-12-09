<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/method-definitions.php';
require_once __DIR__ . '/method-catalog.php';
require_once __DIR__ . '/notifications-lib.php';

$httpMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($httpMethod, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
if ($httpMethod === 'POST') psyspace_check_same_origin();

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    $role = (string)($user['role'] ?? '');
    // Запросить тестирование могут администратор, психолог и классный руководитель.
    if (!in_array($role, ['admin', 'psychologist', 'class_teacher'], true)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    psyspace_require_permission($pdo, $user, 'diagnostics.view');
    if ($httpMethod === 'GET') {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $methods = psyspace_method_catalog_is_visible($pdo, 'sociometry')
            ? [['key' => 'sociometry', 'title' => 'Социометрия']]
            : [];
        foreach (psyspace_method_definitions() as $key => $definition) {
            if (psyspace_method_catalog_is_visible($pdo, (string)$key)) {
                $methods[] = ['key' => (string)$key, 'title' => (string)$definition['title']];
            }
        }
        try {
            $customStmt = $pdo->query("SELECT method_key, title FROM custom_method_definitions WHERE is_visible = 1 ORDER BY title");
            foreach ($customStmt->fetchAll(PDO::FETCH_ASSOC) as $custom) {
                if (psyspace_method_catalog_is_visible($pdo, (string)$custom['method_key'])) {
                    $methods[] = ['key' => (string)$custom['method_key'], 'title' => (string)$custom['title']];
                }
            }
        } catch (PDOException $catalogError) {
            // До установки конструктора пользовательских методик доступны
            // встроенные методики; отсутствие этой таблицы не блокирует запрос.
            $sqlState = (string)($catalogError->errorInfo[0] ?? $catalogError->getCode());
            if ($sqlState !== '42S02') {
                throw $catalogError;
            }
            error_log('[PsySpace] Custom method catalog is not installed; showing built-in methods only.');
        }
        $unique = [];
        foreach ($methods as $item) $unique[$item['key']] = $item;
        psyspace_json(['ok' => true, 'methods' => array_values($unique)]);
    }
    psyspace_require_csrf_header();

    $input = psyspace_read_json();
    $classId = filter_var($input['class_id'] ?? null, FILTER_VALIDATE_INT);
    $methodKey = trim((string)($input['method_key'] ?? ''));
    $rawDateTime = trim((string)($input['start_at'] ?? ''));
    if (!$classId || $classId < 1 || $methodKey === '' || strlen($methodKey) > 100) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }
    psyspace_require_class_access($pdo, $user, (int)$classId);

    psyspace_require_method_catalog_visible($pdo, $methodKey);
    if ($methodKey === 'sociometry') {
        $methodTitle = 'Социометрия';
    } else {
        $definition = psyspace_method_definition($pdo, $methodKey);
        if (!$definition || !psyspace_method_catalog_is_visible($pdo, $methodKey)) {
            psyspace_json(['ok' => false, 'error' => 'method_unavailable'], 409);
        }
        $methodTitle = (string)$definition['title'];
    }
    if ($methodTitle === '') psyspace_json(['ok' => false, 'error' => 'method_unavailable'], 409);

    $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $rawDateTime);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (!$dateTime || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $dateTime->format('Y-m-d\\TH:i') !== $rawDateTime) {
        psyspace_json(['ok' => false, 'error' => 'invalid_datetime'], 400);
    }
    if ($dateTime <= new DateTimeImmutable('now')) {
        psyspace_json(['ok' => false, 'error' => 'datetime_in_past'], 400);
    }

    $classStmt = $pdo->prepare('SELECT name FROM classes WHERE id = :id AND is_active = 1 LIMIT 1');
    $classStmt->execute(['id' => (int)$classId]);
    $className = (string)($classStmt->fetchColumn() ?: '');
    if ($className === '') psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);

    // Старые установки календаря могли хранить visibility как ENUM('private','shared').
    // Запросы тестирования должны быть доступны только администраторам и психологам.
    $visibilityColumn = $pdo->query("SHOW COLUMNS FROM calendar_events LIKE 'visibility'")->fetch(PDO::FETCH_ASSOC);
    $visibilityType = strtolower((string)($visibilityColumn['Type'] ?? ''));
    preg_match('/varchar\\((\\d+)\\)/', $visibilityType, $visibilityLength);
    if ($visibilityColumn && (
        stripos($visibilityType, 'enum(') === 0
        || (isset($visibilityLength[1]) && (int)$visibilityLength[1] < 24)
    )) {
        $pdo->exec("ALTER TABLE calendar_events MODIFY visibility VARCHAR(24) NOT NULL DEFAULT 'private'");
    }

    $startAt = $dateTime->format('Y-m-d H:i:s');
    $endAt = null;
    $title = 'Тестирование для ' . $className;
    $details = "Методика: " . $methodTitle
        . "\nКласс: " . $className
        . "\nЗапросил: " . (string)$user['full_name']
        . "\nСтатус: запрос ожидает организации психологом.";

    $stmt = $pdo->prepare(
        "INSERT INTO calendar_events (owner_id, visibility, title, details, start_at, end_at, all_day)
         VALUES (:owner_id, 'psychologists', :title, :details, :start_at, :end_at, 0)"
    );
    $stmt->execute([
        'owner_id' => (int)$user['id'],
        'title' => $title,
        'details' => $details,
        'start_at' => $startAt,
        'end_at' => $endAt
    ]);
    $eventId = (int)$pdo->lastInsertId();

    psyspace_notify_testing_request($pdo, $user, $eventId, $className, $methodTitle, $startAt);
    psyspace_audit($pdo, $user, 'diagnostics.testing_request', 'calendar_event', $eventId);

    psyspace_json([
        'ok' => true,
        'event_id' => $eventId,
        'class_name' => $className,
        'method_title' => $methodTitle,
        'date_label' => $dateTime->format('d.m.Y H:i')
    ], 201);
} catch (Throwable $e) {
    error_log('[PsySpace] Testing request failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
