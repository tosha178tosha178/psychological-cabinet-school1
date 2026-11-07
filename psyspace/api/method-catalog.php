<?php
declare(strict_types=1);

/**
 * Управление видимостью встроенных методик PsySpace.
 * Скрытие не удаляет определения, историю тестирований или ответы.
 */
function psyspace_method_catalog_keys(): array
{
    require_once __DIR__ . '/method-definitions.php';
    return array_values(array_unique(array_merge(['sociometry'], array_column(psyspace_method_definitions(), 'key'))));
}

function psyspace_method_catalog_is_visible(PDO $pdo, string $methodKey): bool
{
    $stmt = $pdo->prepare('SELECT is_visible FROM method_catalog_visibility WHERE method_key = :method_key LIMIT 1');
    $stmt->execute(['method_key' => $methodKey]);
    $value = $stmt->fetchColumn();

    // Отсутствующая запись сохраняет совместимость и трактуется как видимая.
    return $value === false || (int)$value === 1;
}

function psyspace_require_method_catalog_visible(PDO $pdo, string $methodKey): void
{
    if (!psyspace_method_catalog_is_visible($pdo, $methodKey)) {
        psyspace_json(['ok' => false, 'error' => 'method_unavailable'], 409);
    }
}
