<?php
// Serve a single seekable MP4 from the three versioned media files.
$parts = [];
$total = 0;
foreach (['00', '01', '02'] as $suffix) {
    $file = __DIR__ . '/assets/video/tour-v1.' . $suffix;
    if (!is_readable($file)) {
        http_response_code(404);
        exit;
    }
    $parts[$file] = filesize($file);
    $total += $parts[$file];
}
if ($total !== 26089988) {
    http_response_code(503);
    exit;
}
ini_set('zlib.output_compression', '0');
header('Content-Type: video/mp4');
header('Accept-Ranges: bytes');
$start = 0;
$end = $total - 1;
$range = trim($_SERVER['HTTP_RANGE'] ?? '');
if (preg_match('/^bytes=(\d*)-(\d*)$/i', $range, $m)) {
    if ($m[1] === '') {
        $start = max(0, $total - (int)$m[2]);
    } else {
        $start = (int)$m[1];
        if ($m[2] !== '') {
            $end = min($end, (int)$m[2]);
        }
    }
    if ($start > $end) {
        header("Content-Range: bytes */$total", true, 416);
        exit;
    }
    header("Content-Range: bytes $start-$end/$total", true, 206);
}
header('Cache-Control: public, max-age=604800, immutable');
header('Content-Length: ' . ($end - $start + 1));
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;

$base = 0;
$out = fopen('php://output', 'wb');
foreach ($parts as $file => $length) {
    if ($base > $end || connection_aborted()) break;
    $offset = max(0, $start - $base);
    $count = min($length, $end + 1 - $base) - $offset;
    if ($count > 0) {
        $in = fopen($file, 'rb');
        if (stream_copy_to_stream($in, $out, $count, $offset) !== $count) exit;
        fclose($in);
    }
    $base += $length;
}
