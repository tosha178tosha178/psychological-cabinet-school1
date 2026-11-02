<?php
declare(strict_types=1);

/*
 * ARBR WORLD — безопасный same-origin прокси GeoNames.
 * Разрешены только два фиксированных архива: RU.zip и CY.zip.
 * Кэш хранится вне публичной папки сайта.
 */

header('X-Content-Type-Options: nosniff');

$country = strtoupper((string)($_GET['country'] ?? ''));
$allowed = [
    'RU' => 'https://download.geonames.org/export/dump/RU.zip',
    'CY' => 'https://download.geonames.org/export/dump/CY.zip',
];

if (!isset($allowed[$country])) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Допустимы только RU и CY.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$cacheDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'arbr-geonames-cache';
if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0700, true) && !is_dir($cacheDir)) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Не удалось создать временный кэш.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $country . '.zip';

// Не доверяем одному лишь возрасту кэша: проверяем размер и ZIP-сигнатуру.
// Это защищает от ранее сохранённых пустых или повреждённых архивов.
$cacheValid = false;
if (is_file($cacheFile) && filesize($cacheFile) > 1000) {
    $cachedSignature = @file_get_contents($cacheFile, false, null, 0, 2);
    $cacheValid = ($cachedSignature === 'PK');
}
if (is_file($cacheFile) && !$cacheValid) {
    @unlink($cacheFile);
}
$cacheFresh = $cacheValid && (time() - (int)filemtime($cacheFile) < 86400);

if (!$cacheFresh) {
    $sources = [
        $allowed[$country],
        'https://downloads.tryton.org/geonames/' . $country . '.zip',
    ];

    $downloaded = false;
    $lastError = 'Не удалось загрузить архив GeoNames.';

    foreach ($sources as $source) {
        $tmpFile = $cacheFile . '.tmp';

        if (function_exists('curl_init')) {
            $fp = @fopen($tmpFile, 'wb');
            if ($fp === false) {
                $lastError = 'Не удалось открыть временный файл для записи.';
                continue;
            }

            $ch = curl_init($source);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_USERAGENT => 'ARBR-WORLD/1.0 (GeoNames data import)',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FAILONERROR => true,
            ]);
            $ok = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            fclose($fp);

            if ($ok && $httpCode >= 200 && $httpCode < 300 && is_file($tmpFile) && filesize($tmpFile) > 1000) {
                $downloaded = true;
            } else {
                $lastError = $curlError !== '' ? $curlError : ('HTTP ' . $httpCode);
                @unlink($tmpFile);
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'timeout' => 120,
                    'follow_location' => 1,
                    'user_agent' => 'ARBR-WORLD/1.0 (GeoNames data import)',
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $data = @file_get_contents($source, false, $context);
            if (is_string($data) && strlen($data) > 1000) {
                $downloaded = file_put_contents($tmpFile, $data, LOCK_EX) !== false;
            } else {
                $lastError = 'Сервер не смог получить архив по HTTPS.';
            }
        }

        if ($downloaded) {
            // ZIP-файлы начинаются сигнатурой PK.
            $signature = file_get_contents($tmpFile, false, null, 0, 2);
            if ($signature === 'PK' && @rename($tmpFile, $cacheFile)) {
                break;
            }
            $downloaded = false;
            $lastError = 'Источник вернул файл, который не является ZIP-архивом.';
            @unlink($tmpFile);
        }
    }

    if (!$downloaded || !is_file($cacheFile)) {
        http_response_code(502);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => 'Сервер ARBR не смог получить архив GeoNames.',
            'details' => $lastError,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

header('Content-Type: application/zip');
header('Content-Disposition: inline; filename="' . $country . '.zip"');
header('Content-Length: ' . (string)filesize($cacheFile));
header('Cache-Control: public, max-age=3600');
readfile($cacheFile);
exit;
