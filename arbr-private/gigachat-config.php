
<?php
declare(strict_types=1);

/*
 * ARBR Agent Hub — GigaChat configuration
 * Cloud.ru Foundation Models
 *
 * Секрет вводится непосредственно на сервере.
 * Не выводить содержимое этого файла в браузер.
 */

if (!defined('ARBR_GIGACHAT_BASE_URL')) {
    define(
        'ARBR_GIGACHAT_BASE_URL',
        'https://foundation-models.api.cloud.ru/v1'
    );
}

if (!defined('ARBR_GIGACHAT_MODEL')) {
    define(
        'ARBR_GIGACHAT_MODEL',
        'GigaChat/GigaChat-3-Pro'
    );
}

/*
 * Вставь сюда свой API Key Secret.
 * Не присылай его в чат.
 */
if (!defined('ARBR_GIGACHAT_API_KEY')) {
    define('ARBR_GIGACHAT_API_KEY', 'ВСТАВЬ_СЮДА_API_KEY_SECRET');
}

/*
 * Параметры тестовых запросов.
 */
if (!defined('ARBR_GIGACHAT_CONNECT_TIMEOUT')) {
    define('ARBR_GIGACHAT_CONNECT_TIMEOUT', 10);
}

if (!defined('ARBR_GIGACHAT_TIMEOUT')) {
    define('ARBR_GIGACHAT_TIMEOUT', 40);
}

if (!defined('ARBR_GIGACHAT_MAX_TOKENS')) {
    define('ARBR_GIGACHAT_MAX_TOKENS', 300);
}

/*
 * Проверка обязательной настройки.
 */
function arbr_gigachat_is_configured(): bool
{
    return ARBR_GIGACHAT_API_KEY !== ''
        && ARBR_GIGACHAT_API_KEY !== 'ZTM4NGNlM2UtMjA1MC00ZmU0LWJlMTgtZDc3YzM2YjY4MGFm.c10a68f1b1edd101238cd78890d57b87';
}
