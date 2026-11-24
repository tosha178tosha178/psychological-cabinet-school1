<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
psyspace_require_method('GET');

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (!in_array((string)($user['role'] ?? ''), ['admin', 'psychologist'], true)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $dayInfo = [
        '2026-11-23' => ['number' => 1, 'title' => 'Узнай себя'],
        '2026-11-24' => ['number' => 2, 'title' => 'Научись справляться'],
        '2026-11-25' => ['number' => 3, 'title' => 'Моё настроение сегодня'],
        '2026-11-26' => ['number' => 4, 'title' => 'День поддержки'],
        '2026-11-27' => ['number' => 5, 'title' => 'Завершение недели психологии'],
    ];
    $typeLabels = ['student' => 'Учащийся', 'employee' => 'Сотрудник', 'parent' => 'Родитель'];
    $fieldLabels = [
        'emotion' => 'Эмоция', 'mood' => 'Настроение', 'energy' => 'Оценка сил',
        'support' => 'Наличие поддержки', 'help' => 'К кому можно обратиться',
        'rating' => 'Оценка недели', 'week_rating' => 'Итоговая оценка недели',
        'reflection' => 'Размышление о своих эмоциях', 'emotion_observed' => 'Заметил(а) эмоцию',
        'what_helped' => 'Что помогло', 'situation' => 'Трудная ситуация (без подробностей)',
        'step' => 'Мой возможный шаг', 'action' => 'Мой небольшой шаг',
        'action_step' => 'Мой небольшой шаг', 'support_person' => 'Человек для поддержки',
        'feedback' => 'Обратная связь', 'week_reflection' => 'Итоговые размышления',
        'useful_idea' => 'Полезная мысль', 'next_step' => 'Мой следующий шаг',
    ];

    $stmt = $pdo->query(
        'SELECT r.event_date, r.response_json, r.created_at,
                u.id AS user_id, u.class_name, u.participant_type
         FROM autumn_week_responses r
         INNER JOIN autumn_week_users u ON u.id = r.user_id
         ORDER BY u.class_name, u.id, r.event_date'
    );

    $participants = [];
    $classes = [];
    $activeDates = [];
    $submissions = 0;

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $userId = (string)$row['user_id'];
        $date = (string)$row['event_date'];
        if (!isset($dayInfo[$date])) {
            continue;
        }
        $className = trim((string)($row['class_name'] ?? ''));
        if ($className === '') $className = 'Класс не указан';
        $participantType = (string)($row['participant_type'] ?? 'student');

        if (!isset($participants[$userId])) {
            $participants[$userId] = [
                '_sort_id' => (int)$row['user_id'],
                'class_name' => $className,
                'participant_type_label' => $typeLabels[$participantType] ?? 'Участник',
                'days' => [],
            ];
        }

        $payload = json_decode((string)$row['response_json'], true);
        if (!is_array($payload)) $payload = [];
        $answers = [];
        foreach ($fieldLabels as $key => $label) {
            if (!array_key_exists($key, $payload) || !is_scalar($payload[$key])) continue;
            $value = trim((string)$payload[$key]);
            if ($value === '') continue;
            $answers[] = ['label' => $label, 'value' => $value];
        }

        $participants[$userId]['days'][$date] = [
            'completed' => true,
            'created_at' => (string)($row['created_at'] ?? ''),
            'answers' => $answers,
        ];
        $activeDates[$date] = true;
        $submissions++;
    }

    foreach ($participants as &$participant) {
        $participant['completed_days'] = count($participant['days']);
    }
    unset($participant);

    foreach ($participants as $participant) {
        $className = $participant['class_name'];
        if (!isset($classes[$className])) $classes[$className] = [];
        $classes[$className][] = $participant;
    }
    uksort($classes, 'strnatcasecmp');

    $resultClasses = [];
    foreach ($classes as $className => $classParticipants) {
        usort($classParticipants, static function (array $a, array $b): int {
            return ($a['_sort_id'] ?? 0) <=> ($b['_sort_id'] ?? 0);
        });
        $resultParticipants = [];
        foreach ($classParticipants as $index => $participant) {
            unset($participant['_sort_id']);
            $days = [];
            foreach ($dayInfo as $date => $info) {
                $saved = $participant['days'][$date] ?? null;
                $days[] = [
                    'completed' => is_array($saved),
                    'date_label' => date('d.m', strtotime($date)),
                    'number' => $info['number'],
                    'title' => $info['title'],
                    'created_at' => is_array($saved) ? $saved['created_at'] : '',
                    'answers' => is_array($saved) ? $saved['answers'] : [],
                ];
            }
            $participant['days'] = $days;
            $participant['label'] = 'Участник ' . ($index + 1);
            $resultParticipants[] = $participant;
        }
        $resultClasses[] = ['class_name' => (string)$className, 'participants' => $resultParticipants];
    }

    psyspace_json([
        'ok' => true,
        'week' => ['title' => 'Неделя психологии', 'period' => '23.11–27.11.2026'],
        'stats' => [
            'submissions' => $submissions,
            'participants' => count($participants),
            'active_days' => count($activeDates),
        ],
        'classes' => $resultClasses,
    ]);
} catch (Throwable $e) {
    error_log('[PsySpace Autumn Week report API] ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
