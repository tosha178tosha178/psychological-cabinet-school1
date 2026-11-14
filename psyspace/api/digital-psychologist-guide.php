<?php
declare(strict_types=1);

/**
 * Публичная памятка по записи в федеральный сервис «Цифровой психолог».
 * Источник — опубликованная памятка образовательной организации.
 * URL фиксирован и не принимается от пользователя.
 */
$sourceUrl = 'https://edu.tatar.ru/upload/storage/org901/files/%D0%9F%D0%B0%D0%BC%D1%8F%D1%82%D0%BA%D0%B0_%D0%B4%D0%BB%D1%8F_%D1%80%D0%BE%D0%B4%D0%B8%D1%82%D0%B5%D0%BB%D0%B5%D0%B9_%D0%BF%D0%BE_%D0%A6%D0%B8%D1%84%D1%80%D0%BE%D0%B2%D0%BE%D0%BC%D1%83_%D0%BF%D1%81%D0%B8%D1%85%D0%BE%D0%BB%D0%BE%D0%B3%D1%83.pdf';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}

$body = false;
$status = 0;
if (function_exists('curl_init')) {
    $ch = curl_init($sourceUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'PsySpace/1.0 (+https://psy.edu.ru/client)',
    ]);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $finalUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    if ($finalUrl !== '' && strtolower((string)parse_url($finalUrl, PHP_URL_HOST)) !== 'edu.tatar.ru') {
        $body = false;
    }
} else {
    $context = stream_context_create([
        'http' => ['timeout' => 25, 'follow_location' => 1, 'max_redirects' => 3],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($sourceUrl, false, $context);
    $status = $body === false ? 502 : 200;
}

if (!is_string($body) || $status !== 200 || strlen($body) > 5 * 1024 * 1024 || substr($body, 0, 5) !== '%PDF-') {
    http_response_code(502);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => 'guide_unavailable'], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="digital-psychologist-guide.pdf"');
header('Content-Length: ' . strlen($body));
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
echo $body;
