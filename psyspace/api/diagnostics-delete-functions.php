<?php
declare(strict_types=1);

/** Общие безопасные операции безвозвратного удаления диагностических тестирований. */

function psyspace_require_destructive_admin(PDO $pdo, array $user, string $password): void
{
    if (!psyspace_is_admin($user)) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }
    if ($password === '' || strlen($password) > 4096) {
        psyspace_json(['ok' => false, 'error' => 'admin_password_invalid'], 403);
    }
    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id AND is_active = 1 LIMIT 1');
    $stmt->execute(['id' => (int)$user['id']]);
    $hash = $stmt->fetchColumn();
    if (!is_string($hash) || $hash === '' || !password_verify($password, $hash)) {
        psyspace_json(['ok' => false, 'error' => 'admin_password_invalid'], 403);
    }
}

function psyspace_delete_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = :table LIMIT 1'
    );
    $stmt->execute(['table' => $table]);
    return (bool)$stmt->fetchColumn();
}

function psyspace_delete_ids(PDO $pdo, string $table, string $column, array $ids): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
    if (!$ids || !psyspace_delete_table_exists($pdo, $table)) return 0;
    $holders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare('DELETE FROM `' . $table . '` WHERE `' . $column . '` IN (' . $holders . ')');
    $stmt->execute($ids);
    return $stmt->rowCount();
}

function psyspace_delete_sociometry_sessions(PDO $pdo, array $sessionIds): array
{
    $sessionIds = array_values(array_unique(array_filter(array_map('intval', $sessionIds), static fn($id) => $id > 0)));
    if (!$sessionIds) return ['sessions' => 0, 'responses' => 0, 'choices' => 0, 'pins' => 0, 'connections' => 0, 'conclusions' => 0];

    $holders = implode(',', array_fill(0, count($sessionIds), '?'));
    $choices = 0;
    if (psyspace_delete_table_exists($pdo, 'sociometry_choices') && psyspace_delete_table_exists($pdo, 'sociometry_responses')) {
        $stmt = $pdo->prepare(
            'DELETE ch FROM sociometry_choices ch
             INNER JOIN sociometry_responses r ON r.id = ch.response_id
             WHERE r.session_id IN (' . $holders . ')'
        );
        $stmt->execute($sessionIds);
        $choices = $stmt->rowCount();
    }
    $responses = psyspace_delete_ids($pdo, 'sociometry_responses', 'session_id', $sessionIds);
    $conclusions = psyspace_delete_ids($pdo, 'sociometry_conclusions', 'session_id', $sessionIds);
    $pins = psyspace_delete_ids($pdo, 'sociometry_pins', 'session_id', $sessionIds);
    $connections = psyspace_delete_ids($pdo, 'sociometry_connections', 'session_id', $sessionIds);
    $sessions = psyspace_delete_ids($pdo, 'sociometry_sessions', 'id', $sessionIds);

    return compact('sessions', 'responses', 'choices', 'pins', 'connections', 'conclusions');
}

function psyspace_delete_method_test_sessions(PDO $pdo, array $sessionIds): array
{
    $sessionIds = array_values(array_unique(array_filter(array_map('intval', $sessionIds), static fn($id) => $id > 0)));
    if (!$sessionIds) return ['sessions' => 0, 'responses' => 0, 'pins' => 0, 'connections' => 0, 'attempt_limits' => 0];

    // Удаляем все связанные записи явно, чтобы не зависеть от настроек внешних ключей.
    $responses = psyspace_delete_ids($pdo, 'method_test_responses', 'session_id', $sessionIds);
    $pins = psyspace_delete_ids($pdo, 'method_test_pins', 'session_id', $sessionIds);
    $connections = psyspace_delete_ids($pdo, 'method_test_connections', 'session_id', $sessionIds);
    $attemptLimits = psyspace_delete_ids($pdo, 'method_test_attempt_limits', 'session_id', $sessionIds);
    $sessions = psyspace_delete_ids($pdo, 'method_test_sessions', 'id', $sessionIds);

    return [
        'sessions' => $sessions,
        'responses' => $responses,
        'pins' => $pins,
        'connections' => $connections,
        'attempt_limits' => $attemptLimits,
    ];
}

function psyspace_delete_front_test_sessions(PDO $pdo, array $frontSessionIds): array
{
    $frontSessionIds = array_values(array_unique(array_filter(array_map('intval', $frontSessionIds), static fn($id) => $id > 0)));
    if (!$frontSessionIds) {
        return ['front_sessions' => 0, 'front_connections' => 0, 'front_pins' => 0, 'methods' => 0,
            'sessions' => 0, 'responses' => 0, 'choices' => 0, 'pins' => 0, 'connections' => 0];
    }

    $holders = implode(',', array_fill(0, count($frontSessionIds), '?'));
    $sociometryIds = [];
    $methodIds = [];
    if (psyspace_delete_table_exists($pdo, 'front_test_methods')) {
        $stmt = $pdo->prepare('SELECT method_key,method_session_id FROM front_test_methods WHERE front_session_id IN (' . $holders . ')');
        $stmt->execute($frontSessionIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $child) {
            if ((string)$child['method_key'] === 'sociometry') $sociometryIds[] = (int)$child['method_session_id'];
            else $methodIds[] = (int)$child['method_session_id'];
        }
    }

    $frontPins = psyspace_delete_ids($pdo, 'front_test_pins', 'front_session_id', $frontSessionIds);
    $frontConnections = psyspace_delete_ids($pdo, 'front_test_connections', 'front_session_id', $frontSessionIds);
    $methods = psyspace_delete_ids($pdo, 'front_test_methods', 'front_session_id', $frontSessionIds);
    $sociometry = psyspace_delete_sociometry_sessions($pdo, $sociometryIds);
    $methodTests = psyspace_delete_method_test_sessions($pdo, $methodIds);
    $frontSessions = psyspace_delete_ids($pdo, 'front_test_sessions', 'id', $frontSessionIds);

    return [
        'front_sessions' => $frontSessions,
        'front_connections' => $frontConnections,
        'front_pins' => $frontPins,
        'methods' => $methods,
        'sessions' => $sociometry['sessions'] + $methodTests['sessions'],
        'responses' => $sociometry['responses'] + $methodTests['responses'],
        'choices' => $sociometry['choices'],
        'pins' => $sociometry['pins'] + $methodTests['pins'],
        'connections' => $sociometry['connections'] + $methodTests['connections'],
        'method_sessions' => $methodTests['sessions'],
        'method_responses' => $methodTests['responses'],
        'method_pins' => $methodTests['pins'],
        'method_connections' => $methodTests['connections'],
        'method_attempt_limits' => $methodTests['attempt_limits'],
    ];
}
