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
    try {
        $stmt = $pdo->prepare('SELECT is_visible FROM method_catalog_visibility WHERE method_key = :method_key LIMIT 1');
        $stmt->execute(['method_key' => $methodKey]);
        $value = $stmt->fetchColumn();

        // Отсутствующая запись сохраняет совместимость и трактуется как видимая.
        return $value === false || (int)$value === 1;
    } catch (PDOException $e) {
        // Миграция управления видимостью каталога необязательна для показа
        // встроенных методик: до её установки считаем их видимыми.
        $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
        if ($sqlState !== '42S02') {
            throw $e;
        }
        error_log('[PsySpace] Method visibility table is not installed; built-in methods remain visible.');
        return true;
    }
}

function psyspace_require_method_catalog_visible(PDO $pdo, string $methodKey): void
{
    if (!psyspace_method_catalog_is_visible($pdo, $methodKey)) {
        psyspace_json(['ok' => false, 'error' => 'method_unavailable'], 409);
    }
}

/**
 * Возвращает встроенную или пользовательскую методику в едином формате.
 * Исторические встроенные определения остаются неизменными.
 */
function psyspace_method_definition(PDO $pdo, string $methodKey): ?array
{
    $builtIn = psyspace_method_definitions()[$methodKey] ?? null;
    if (is_array($builtIn)) return $builtIn;

    $stmt = $pdo->prepare('SELECT method_key,title,description,age,definition_json FROM custom_method_definitions WHERE method_key=:key AND is_visible=1 LIMIT 1');
    $stmt->execute(['key' => $methodKey]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $definition = json_decode((string)$row['definition_json'], true);
    if (!is_array($definition) || !is_array($definition['questions'] ?? null)) return null;
    return [
        'key' => (string)$row['method_key'],
        'title' => (string)$row['title'],
        'category' => 'custom',
        'description' => (string)$row['description'],
        'age' => (string)$row['age'],
        'questions' => $definition['questions'],
        'custom' => true,
    ];
}
