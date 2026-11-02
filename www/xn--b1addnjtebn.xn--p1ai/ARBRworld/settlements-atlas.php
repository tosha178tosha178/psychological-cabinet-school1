<?php
declare(strict_types=1);

/* ARBR WORLD — отдача заранее собранного сжатого атласа. */

$file = __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'settlements-atlas.geojson.gz';

header('X-Content-Type-Options: nosniff');
header('Content-Type: application/geo+json; charset=utf-8');
header('Content-Encoding: gzip');
header('Cache-Control: public, max-age=86400');
header('Vary: Accept-Encoding');

if (!is_file($file) || filesize($file) < 100) {
    http_response_code(503);
    header('Content-Encoding: identity');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'ok' => false,
        'error' => 'Атлас поселений ещё не собран на сервере. Запустите build-settlement-atlas.php.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

header('Content-Length: ' . (string)filesize($file));
readfile($file);
exit;
