<?php
declare(strict_types=1);

namespace ARBR\AI\Providers;

use ARBR\AI\AIProvider;
use RuntimeException;

final class CloudRuProvider implements AIProvider
{
    public function complete(string $systemPrompt, string $userPrompt): array
    {
        foreach ([
            'ARBR_GIGACHAT_BASE_URL',
            'ARBR_GIGACHAT_MODEL',
            'ARBR_GIGACHAT_API_KEY',
        ] as $constant) {
            if (!defined($constant) || trim((string) constant($constant)) === '') {
                throw new RuntimeException('Конфигурация ARBR AI не заполнена.');
            }
        }

        if (!function_exists('curl_init')) {
            throw new RuntimeException('На сервере недоступен PHP cURL.');
        }

        $baseUrl = rtrim((string) ARBR_GIGACHAT_BASE_URL, '/');
        $model = (string) ARBR_GIGACHAT_MODEL;
        $apiKey = (string) ARBR_GIGACHAT_API_KEY;

        $timeout = defined('ARBR_GIGACHAT_TIMEOUT')
            ? max(10, (int) ARBR_GIGACHAT_TIMEOUT)
            : 90;
        $connectTimeout = defined('ARBR_GIGACHAT_CONNECT_TIMEOUT')
            ? max(5, (int) ARBR_GIGACHAT_CONNECT_TIMEOUT)
            : 15;
        // Координатор возвращает единый JSON с аналитикой и стратегическим планом.
        // Поднимаем нижнюю границу до 8192, чтобы старое значение 3072/4096
        // в приватной конфигурации не продолжало незаметно обрезать отчёт.
        // Более высокое значение из конфигурации допускается, но ограничено 12288.
        $maxTokens = defined('ARBR_GIGACHAT_MAX_TOKENS')
            ? max(8192, min(12288, (int) ARBR_GIGACHAT_MAX_TOKENS))
            : 8192;

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            // Ask the endpoint/model to constrain the answer to syntactically valid JSON.
            // The prompt still defines the required ARBR report structure.
            'response_format' => [
                'type' => 'json_object',
            ],
            'max_completion_tokens' => $maxTokens,
            'n' => 1,
            'stream' => false,
        ];

        $json = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        if ($json === false) {
            throw new RuntimeException('Не удалось подготовить запрос к модели.');
        }

        $handle = curl_init($baseUrl . '/chat/completions');

        if ($handle === false) {
            error_log('[ARBR AI provider] cURL initialization failed.');
            throw new RuntimeException('Не удалось инициализировать соединение с моделью.');
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $requestStartedAt = microtime(true);
        $responseBody = curl_exec($handle);
        $curlError = curl_errno($handle);
        $curlErrorMessage = curl_error($handle);
        $httpStatus = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $requestDurationMs = (int) round((microtime(true) - $requestStartedAt) * 1000);
        curl_close($handle);

        if ($responseBody === false || $curlError !== 0) {
            // Do not log API keys, request headers, prompts, or response bodies.
            error_log(sprintf(
                '[ARBR AI provider] cURL request failed: errno=%d; error=%s; http_status=%d; duration_ms=%d',
                $curlError,
                $curlErrorMessage !== '' ? $curlErrorMessage : 'No cURL error details',
                $httpStatus,
                $requestDurationMs
            ));
            throw new RuntimeException('Не удалось связаться с AI-провайдером. Попробуйте позже.');
        }

        $decoded = json_decode((string) $responseBody, true);

        if (!is_array($decoded)) {
            throw new RuntimeException('AI-провайдер вернул некорректный ответ.');
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            if ($httpStatus === 401 || $httpStatus === 403) {
                throw new RuntimeException('AI-провайдер отклонил авторизацию. Проверьте серверную конфигурацию.');
            }
            if ($httpStatus === 429) {
                throw new RuntimeException('Достигнут лимит запросов AI-провайдера. Попробуйте позже.');
            }
            if ($httpStatus === 400 || $httpStatus === 422) {
                error_log(sprintf(
                    '[ARBR AI provider] Request rejected: http_status=%d; model=%s; response_format=json_object',
                    $httpStatus,
                    $model
                ));
                throw new RuntimeException(
                    'AI-провайдер отклонил запрос в JSON-режиме (HTTP ' . $httpStatus . '). '
                    . 'Возможно, выбранная модель не поддерживает этот формат. Отчёт не создан; проверьте журнал PHP.'
                );
            }
            throw new RuntimeException('AI-провайдер временно недоступен (HTTP ' . $httpStatus . ').');
        }

        $text = $decoded['choices'][0]['message']['content'] ?? null;

        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('Модель вернула пустой аналитический ответ.');
        }

        $usage = is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [];

        return [
            'text' => trim($text),
            'model' => (string) ($decoded['model'] ?? $model),
            'usage' => [
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
            ],
            'finish_reason' => (string) ($decoded['choices'][0]['finish_reason'] ?? ''),
        ];
    }
}
