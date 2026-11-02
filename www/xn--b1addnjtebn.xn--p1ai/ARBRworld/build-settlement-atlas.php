<?php
declare(strict_types=1);

/*
 * ARBR WORLD — однократная серверная сборка атласа поселений.
 * Запуск не открывает карту и не использует браузер пользователя.
 * После успешной сборки файл data/settlements-atlas.geojson.gz
 * будет обслуживаться отдельным read-only endpoint.
 */

const ARBR_BUILD_TOKEN = 'ARBR-ATLAS-INIT-2026-11-02-8f4c2d91b76a5e30';

@set_time_limit(0);
@ini_set('max_execution_time', '0');
@ini_set('memory_limit', '512M');
ignore_user_abort(true);

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

function arbrBuildPage(string $title, string $message, bool $success = false): void {
    http_response_code($success ? 200 : 500);
    header('Content-Type: text/html; charset=utf-8');
    $color = $success ? '#b7e6b1' : '#f0b5a8';
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>';
    echo '<body style="margin:0;background:#102319;color:#eeeadd;font:16px/1.6 Arial,sans-serif;padding:24px">';
    echo '<main style="max-width:760px;margin:5vh auto;padding:24px;border:1px solid #9a8353;border-radius:16px;background:#172d20">';
    echo '<h1 style="color:#e7d39d">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
    echo '<p style="color:' . $color . ';white-space:pre-wrap">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    echo '</main></body></html>';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>Сборка атласа ARBR WORLD</title><body style="margin:0;background:#102319;color:#eeeadd;font:16px Arial;padding:24px">';
    echo '<main style="max-width:620px;margin:8vh auto;padding:24px;border:1px solid #9a8353;border-radius:16px;background:#172d20">';
    echo '<h1 style="color:#e7d39d">Сборка атласа ARBR WORLD</h1>';
    echo '<p>Эта операция выполняется на сервере REG.RU. Страницу карты открывать не нужно.</p>';
    echo '<p>Сервер скачает исходные архивы России и Кипра, извлечёт населённые пункты и создаст сжатый файл атласа.</p>';
    echo '<form method="post"><label>Ключ запуска<br><input type="password" name="key" required autocomplete="off" style="box-sizing:border-box;width:100%;padding:12px;margin:8px 0 16px;border-radius:8px;border:1px solid #9a8353;background:#0c1d13;color:white"></label><button style="padding:12px 18px;border:0;border-radius:8px;background:#b89b5b;color:#172319;font-weight:bold">Начать сборку на сервере</button></form>';
    echo '</main></body></html>';
    exit;
}

$provided = (string)($_POST['key'] ?? '');
if (!hash_equals(ARBR_BUILD_TOKEN, $provided)) {
    http_response_code(403);
    exit('Доступ запрещён.');
}

if (!class_exists('ZipArchive')) {
    arbrBuildPage('Необходима поддержка ZIP', 'На хостинге PHP не обнаружено расширение ZipArchive. Атлас не собран. Нужно будет выбрать альтернативный способ серверной распаковки.');
    exit;
}

$targetDir = __DIR__ . DIRECTORY_SEPARATOR . 'data';
if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
    arbrBuildPage('Ошибка', 'Не удалось создать папку ARBRworld/data/. Проверь права записи папки ARBRworld.');
    exit;
}

$tmpDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'arbr-world-atlas-build';
if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
    arbrBuildPage('Ошибка', 'Не удалось создать временную папку на сервере.');
    exit;
}

function arbrZipIsValid(string $path, string $country): bool {
    if (!is_file($path) || filesize($path) < 1000) return false;
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return false;
    $valid = $zip->locateName($country . '.txt') !== false;
    $zip->close();
    return $valid;
}

function arbrDownloadZip(string $country, string $tmpDir): string {
    $target = $tmpDir . DIRECTORY_SEPARATOR . $country . '.zip';
    if (arbrZipIsValid($target, $country)) return $target;

    $sources = [
        'https://download.geonames.org/export/dump/' . $country . '.zip',
        'https://downloads.tryton.org/geonames/' . $country . '.zip'
    ];
    $lastError = 'Источники GeoNames недоступны.';

    foreach ($sources as $source) {
        $part = $target . '.part';
        @unlink($part);

        if (function_exists('curl_init')) {
            $fp = @fopen($part, 'wb');
            if (!$fp) {
                $lastError = 'Не удалось создать временный ZIP-файл.';
                continue;
            }
            $ch = curl_init($source);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 25,
                CURLOPT_TIMEOUT => 600,
                CURLOPT_USERAGENT => 'ARBR-WORLD-Atlas-Builder/1.0',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FAILONERROR => true
            ]);
            $ok = curl_exec($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            fclose($fp);
            if (!$ok || $http < 200 || $http >= 300) {
                $lastError = $error !== '' ? $error : ('HTTP ' . $http);
                @unlink($part);
                continue;
            }
        } else {
            $context = stream_context_create([
                'http' => ['timeout' => 600, 'follow_location' => 1, 'user_agent' => 'ARBR-WORLD-Atlas-Builder/1.0'],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]
            ]);
            $data = @file_get_contents($source, false, $context);
            if (!is_string($data) || strlen($data) < 1000 || file_put_contents($part, $data, LOCK_EX) === false) {
                $lastError = 'PHP не смог скачать ZIP по HTTPS.';
                @unlink($part);
                continue;
            }
        }

        if (arbrZipIsValid($part, $country)) {
            @rename($part, $target);
            if (arbrZipIsValid($target, $country)) return $target;
        } else {
            $lastError = 'Скачанный файл не является корректным архивом ' . $country . '.zip.';
        }
        @unlink($part);
    }

    throw new RuntimeException('Не удалось получить ' . $country . '.zip: ' . $lastError);
}

function arbrRussianName(array $row): string {
    $fallback = trim((string)($row[1] ?? ''));
    $alternates = (string)($row[3] ?? '');
    if ($alternates !== '') {
        foreach (explode(',', $alternates) as $name) {
            $name = trim($name);
            if ($name !== '' && preg_match('/[А-Яа-яЁё]/u', $name)) return $name;
        }
    }
    return $fallback;
}


function arbrHashSettlement(string $value): int {
    $hash = 2166136261;
    $length = strlen($value);
    for ($i = 0; $i < $length; $i++) {
        $hash ^= ord($value[$i]);
        $hash = ($hash * 16777619) & 0xffffffff;
    }
    return $hash;
}

function arbrSettlementStyle(string $country, float $lon, float $lat, array $styles): array {
    if ($country === 'CY') return $styles['cyprus'];
    if ($lon >= 110) return $styles['farEast'];
    if ($lon >= 70) return $styles['siberia'];
    if ($lon >= 55) return $styles['ural'];
    if ($lat < 50) return $styles['south'];
    if ($lat >= 62) return $styles['north'];
    if ($lon < 36) return $styles['northwest'];
    return $styles['central'];
}

function arbrCanonicalCities(): array {
    return [
        ['name'=>'ЭВЕРГАРД','coords'=>[37.6173,55.7558]],
        ['name'=>'СИЛЬВЕРПОРТ','coords'=>[30.3141,59.9386]],
        ['name'=>'ЖЕЛЕЗНЫЕ ВРАТА','coords'=>[60.5975,56.8389]],
        ['name'=>'СЕВЕРНЫЙ ОПЛОТ','coords'=>[82.9204,55.0302]],
        ['name'=>'ЭЛЬДАРИН','coords'=>[49.1064,55.7961]],
        ['name'=>'ИЗУМРУДНАЯ ГАВАНЬ','coords'=>[131.8855,43.1155]],
        ['name'=>'СОЛНЕЧНЫЙ БАСТИОН','coords'=>[39.7015,47.2357]],
        ['name'=>'ЛЕДЯНАЯ КРЕПОСТЬ','coords'=>[33.0827,68.9707]],
        ['name'=>'ВОРОТА ВОСТОКА','coords'=>[135.0721,48.4827]],
        ['name'=>'ГОРНЫЙ ПРЕДЕЛ','coords'=>[92.8526,56.0153]],
        ['name'=>'ЗАПАДНЫЙ РУБЕЖ','coords'=>[20.5073,54.7104]],
        ['name'=>'ОЗЁРНЫЙ ГОРОД','coords'=>[104.2964,52.2864]]
    ];
}

function arbrFantasySettlementName(int $id, string $country, float $lon, float $lat, string $adminCode, array $styles, array $canonical): array {
    $override = null;
    $best = INF;
    if ($country === 'RU') {
        foreach ($canonical as $city) {
            $cx = $city['coords'][0];
            $cy = $city['coords'][1];
            $dx = ($lon - $cx) * cos($cy * M_PI / 180);
            $dy = $lat - $cy;
            $distance = sqrt($dx * $dx + $dy * $dy);
            if ($distance < $best) {
                $best = $distance;
                $override = $city;
            }
        }
        if ($best >= 0.18) $override = null;
    }
    if ($override !== null) return [$override['name'], true];

    $style = arbrSettlementStyle($country, $lon, $lat, $styles);
    $seed = (string)$id . '|' . $country . '|' . $adminCode;
    $form = $style['forms'][arbrHashSettlement($seed . '|form') % count($style['forms'])];
    $root = $style['roots'][arbrHashSettlement($seed . '|root') % count($style['roots'])];
    $place = $style['places'][arbrHashSettlement($seed . '|place') % count($style['places'])];
    return [$form[0] . ' ' . $form[1] . ' ' . $root . ' ' . $place, false];
}

function arbrWriteCountry(string $country, string $zipPath, $output, bool &$first, int &$count, array $styles, array $canonical): void {
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('Не удалось открыть архив ' . $country . '.zip.');
    }
    $stream = $zip->getStream($country . '.txt');
    if (!$stream) {
        $zip->close();
        throw new RuntimeException('В архиве ' . $country . '.zip отсутствует ' . $country . '.txt.');
    }

    while (($line = fgets($stream)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($line === '') continue;
        $row = explode("\t", $line);
        if (($row[6] ?? '') !== 'P' || ($row[8] ?? '') !== $country) continue;

        $id = (int)($row[0] ?? 0);
        $lat = (float)($row[4] ?? 0);
        $lon = (float)($row[5] ?? 0);
        if ($id <= 0 || !is_finite($lat) || !is_finite($lon) || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) continue;

        $admin1 = (string)($row[10] ?? '');
        $admin2 = (string)($row[11] ?? '');
        [$fantasyName, $isCanonical] = arbrFantasySettlementName($id, $country, $lon, $lat, $admin1, $styles, $canonical);
        $mapName = preg_replace('/\s+(у|за|под|на|среди|в)\s+.*$/u', '', $fantasyName);
        $feature = [
            'type' => 'Feature',
            'id' => $id,
            'properties' => [
                'geonameId' => $id,
                'realName' => arbrRussianName($row),
                'fantasyName' => $fantasyName,
                'mapName' => $mapName,
                'country' => $country,
                'admin1' => $admin1,
                'admin2' => $admin2,
                'featureCode' => (string)($row[7] ?? 'PPL'),
                'population' => (int)($row[14] ?? 0),
                'canonical' => $isCanonical
            ],
            'geometry' => ['type' => 'Point', 'coordinates' => [$lon, $lat]]
        ];

        $json = json_encode($feature, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) continue;
        if (!$first) gzwrite($output, ',');
        gzwrite($output, $json);
        $first = false;
        $count++;
    }

    fclose($stream);
    $zip->close();
}

try {
    $stylesPath = __DIR__ . DIRECTORY_SEPARATOR . 'settlement-name-styles.json';
    $stylesRaw = @file_get_contents($stylesPath);
    $styles = is_string($stylesRaw) ? json_decode($stylesRaw, true) : null;
    if (!is_array($styles) || count($styles) !== 8) {
        throw new RuntimeException('Не найден или повреждён файл settlement-name-styles.json.');
    }
    $canonical = arbrCanonicalCities();

    $ruZip = arbrDownloadZip('RU', $tmpDir);
    $cyZip = arbrDownloadZip('CY', $tmpDir);

    $finalFile = $targetDir . DIRECTORY_SEPARATOR . 'settlements-atlas.geojson.gz';
    $tempFile = $finalFile . '.tmp';
    @unlink($tempFile);
    $output = gzopen($tempFile, 'wb6');
    if (!$output) throw new RuntimeException('Не удалось создать сжатый файл атласа.');

    gzwrite($output, '{"type":"FeatureCollection","features":[');
    $first = true;
    $count = 0;
    arbrWriteCountry('RU', $ruZip, $output, $first, $count, $styles, $canonical);
    $ruCount = $count;
    arbrWriteCountry('CY', $cyZip, $output, $first, $count, $styles, $canonical);
    $cyCount = $count - $ruCount;
    gzwrite($output, ']}');
    gzclose($output);

    if (!is_file($tempFile) || filesize($tempFile) < 100) {
        @unlink($tempFile);
        throw new RuntimeException('Итоговый атлас пуст или не был создан.');
    }
    if (!@rename($tempFile, $finalFile)) {
        @unlink($tempFile);
        throw new RuntimeException('Не удалось сохранить итоговый файл в ARBRworld/data/. Проверь права записи.');
    }

    $size = number_format(filesize($finalFile) / 1024 / 1024, 2, ',', ' ') . ' МБ';
    arbrBuildPage(
        'Атлас ARBR WORLD готов',
        'Сборка выполнена на сервере.\n\nРоссия: ' . number_format($ruCount, 0, ',', ' ') .
        ' поселений\nКипр: ' . number_format($cyCount, 0, ',', ' ') .
        ' поселений\nВсего: ' . number_format($count, 0, ',', ' ') .
        ' поселений\nСжатый файл: ' . $size .
        '\n\nФайл сохранён: ARBRworld/data/settlements-atlas.geojson.gz\nТеперь можно закрыть эту страницу. Карта будет загружать готовый атлас с сервера.',
        true
    );
} catch (Throwable $error) {
    @unlink($targetDir . DIRECTORY_SEPARATOR . 'settlements-atlas.geojson.gz.tmp');
    error_log('ARBR WORLD atlas builder: ' . $error->getMessage());
    arbrBuildPage('Сборка не завершена', $error->getMessage());
}
