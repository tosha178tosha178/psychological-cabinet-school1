<?php
declare(strict_types=1);

/**
 * Внутренние функции уведомлений. Содержимое уведомлений не включает
 * запросы, результаты консультаций, ФИО учащихся или протоколы бесед.
 */
function psyspace_notification_store(
    PDO $pdo,
    array $creator,
    string $eventType,
    string $title,
    string $message,
    string $targetPage,
    ?int $relatedId,
    array $recipientIds
): ?int {
    $creatorId = (int)($creator['id'] ?? 0);
    $recipientIds = array_values(array_unique(array_filter(
        array_map('intval', $recipientIds),
        static fn(int $id): bool => $id > 0 && $id !== $creatorId
    )));
    if (!$recipientIds) return null;

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO psyspace_notifications
             (event_type, title, message, target_page, related_id, created_by)
             VALUES (:event_type, :title, :message, :target_page, :related_id, :created_by)'
        );
        $stmt->execute([
            'event_type' => $eventType,
            'title' => $title,
            'message' => $message,
            'target_page' => $targetPage,
            'related_id' => $relatedId,
            'created_by' => $creatorId
        ]);
        $notificationId = (int)$pdo->lastInsertId();

        $recipientStmt = $pdo->prepare(
            'INSERT IGNORE INTO psyspace_notification_recipients (notification_id, user_id)
             VALUES (:notification_id, :user_id)'
        );
        foreach ($recipientIds as $userId) {
            $recipientStmt->execute(['notification_id' => $notificationId, 'user_id' => $userId]);
        }
        return $notificationId;
    } catch (Throwable $e) {
        // Сбой уведомлений не должен отменять создание мероприятия/консультации.
        error_log('[PsySpace] Could not store notification: ' . $e->getMessage());
        return null;
    }
}

function psyspace_notification_staff_ids(PDO $pdo): array {
    $stmt = $pdo->query(
        "SELECT id FROM users
         WHERE is_active = 1 AND role IN ('admin', 'psychologist')"
    );
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function psyspace_notification_class_teacher_ids(PDO $pdo, array $classIds): array {
    $classIds = array_values(array_unique(array_filter(array_map('intval', $classIds), static fn(int $id): bool => $id > 0)));
    if (!$classIds) return [];
    $marks = implode(',', array_fill(0, count($classIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT DISTINCT u.id
         FROM users u
         INNER JOIN user_class_access uca ON uca.user_id = u.id
         INNER JOIN classes c ON c.id = uca.class_id AND c.is_active = 1
         WHERE u.is_active = 1 AND u.role = 'class_teacher'
           AND uca.class_id IN ($marks)"
    );
    $stmt->execute($classIds);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function psyspace_notify_calendar_event(
    PDO $pdo,
    array $creator,
    int $eventId,
    string $visibility,
    array $classIds,
    string $title,
    string $startAt
): void {
    $recipients = [];
    if ($visibility === 'shared') {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE is_active = 1 AND id <> :creator_id');
        $stmt->execute(['creator_id' => (int)$creator['id']]);
        $recipients = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } elseif ($visibility === 'psychologists') {
        $recipients = psyspace_notification_staff_ids($pdo);
    } elseif ($visibility === 'classes') {
        $recipients = array_merge(
            psyspace_notification_staff_ids($pdo),
            psyspace_notification_class_teacher_ids($pdo, $classIds)
        );
    } else {
        // Личные события не рассылаются другим сотрудникам.
        return;
    }

    $date = date('d.m.Y H:i', strtotime($startAt));
    psyspace_notification_store(
        $pdo, $creator, 'calendar_event_created',
        'Новое мероприятие в календаре',
        $title . ' · ' . $date,
        'calendar', $eventId, $recipients
    );
}

function psyspace_notify_testing_request(PDO $pdo, array $creator, int $eventId, string $className, string $methodTitle, string $startAt): void {
    $date = date('d.m.Y H:i', strtotime($startAt));
    psyspace_notification_store(
        $pdo, $creator, 'testing_request_created',
        'Новый запрос на тестирование',
        'Класс: ' . $className . ' · Методика: ' . $methodTitle . ' · Дата и время: ' . $date,
        'calendar', $eventId,
        psyspace_notification_staff_ids($pdo)
    );
}

function psyspace_notify_consultation_request(PDO $pdo, array $creator, int $consultationId, string $desiredAt): void {
    $date = date('d.m.Y H:i', strtotime($desiredAt));
    psyspace_notification_store(
        $pdo, $creator, 'consultation_request_created',
        'Новая заявка на консультацию',
        'Классный руководитель подал заявку. Желаемая дата: ' . $date,
        'consultations', $consultationId,
        psyspace_notification_staff_ids($pdo)
    );
}

function psyspace_notify_consultation_class(
    PDO $pdo,
    array $creator,
    int $classId,
    int $consultationId,
    string $desiredAt,
    string $eventType = 'consultation_created'
): void {
    $classStmt = $pdo->prepare('SELECT name FROM classes WHERE id = :id AND is_active = 1 LIMIT 1');
    $classStmt->execute(['id' => $classId]);
    $className = (string)($classStmt->fetchColumn() ?: 'класса');
    $recipients = array_merge(
        psyspace_notification_staff_ids($pdo),
        psyspace_notification_class_teacher_ids($pdo, [$classId])
    );
    $date = date('d.m.Y H:i', strtotime($desiredAt));
    psyspace_notification_store(
        $pdo, $creator, $eventType,
        'Новая консультация в календаре',
        'Класс: ' . $className . ' · ' . $date,
        'consultations', $consultationId, $recipients
    );
}

function psyspace_notify_user(PDO $pdo, array $creator, int $recipientId, string $title, string $message, string $targetPage, int $relatedId): void {
    psyspace_notification_store(
        $pdo, $creator, 'consultation_status_changed',
        $title, $message, $targetPage, $relatedId, [$recipientId]
    );
}
