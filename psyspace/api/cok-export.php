<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/method-definitions.php';
require_once __DIR__ . '/method-catalog.php';

function cok_number($value): ?float {
    if (is_int($value) || is_float($value)) return (float)$value;
    if (is_string($value) && trim($value) !== '' && is_numeric(str_replace(',', '.', trim($value)))) {
        return (float)str_replace(',', '.', trim($value));
    }
    return null;
}

function cok_scalar($value): ?string {
    if (is_scalar($value)) {
        $value = trim((string)$value);
        return $value === '' ? null : $value;
    }
    if (is_array($value)) {
        foreach (['value', 'score', 'choice', 'selected'] as $key) {
            if (array_key_exists($key, $value) && is_scalar($value[$key])) return cok_scalar($value[$key]);
        }
    }
    return null;
}

function cok_response_score(array $response): ?float {
    return array_key_exists('score', $response) ? cok_number($response['score']) : null;
}

/** Возвращает Фамилию и первую букву имени для списка КОК. */
function cok_student_short_name($value): string {
    $name = trim((string)$value);
    if ($name === '') return '';
    $parts = preg_split('/\\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts) || count($parts) < 2) return $name;
    $firstNameInitial = mb_substr($parts[1], 0, 1, 'UTF-8');
    return $parts[0] . ' ' . $firstNameInitial . '.';
}

/** Суммирует фактически начисленные баллы по ключу ответов методики. */
function cok_sum_answer_scores(array $response, array $definition): ?int {
    $answers = is_array($response['answers'] ?? null) ? $response['answers'] : [];
    $questions = is_array($definition['questions'] ?? null) ? $definition['questions'] : [];
    if (!$questions) return null;
    $answered = 0;
    $total = 0;
    foreach ($questions as $question) {
        if (!is_array($question)) continue;
        $questionId = (string)($question['id'] ?? '');
        if ($questionId === '' || !array_key_exists($questionId, $answers)) continue;
        $answer = cok_scalar($answers[$questionId]);
        if ($answer === null) continue;
        foreach (($question['options'] ?? []) as $option) {
            if (!is_array($option)) continue;
            $optionValue = cok_scalar($option['value'] ?? null);
            if ($optionValue === null || $optionValue !== $answer) continue;
            $score = cok_number($option['score'] ?? null);
            if ($score !== null) {
                $total += (int)$score;
                $answered++;
            }
            break;
        }
    }
    return $answered > 0 ? $total : null;
}

/**
 * Возвращает количество правильных ответов в серии Равена.
 * Балл ответа берётся из серверного ключа методики, а не из общего score
 * (который хранится как нормированный показатель).
 */
function cok_raven_correct_count(array $response, array $definition): ?int {
    $answers = is_array($response['answers'] ?? null) ? $response['answers'] : [];
    $questions = is_array($definition['questions'] ?? null) ? $definition['questions'] : [];
    if (!$questions) return null;

    $answered = 0;
    $correct = 0;
    foreach ($questions as $question) {
        if (!is_array($question)) continue;
        $questionId = (string)($question['id'] ?? '');
        if ($questionId === '' || !array_key_exists($questionId, $answers)) continue;
        $answer = cok_scalar($answers[$questionId]);
        if ($answer === null) continue;

        foreach (($question['options'] ?? []) as $option) {
            if (!is_array($option)) continue;
            $optionValue = cok_scalar($option['value'] ?? null);
            if ($optionValue === null || $optionValue !== $answer) continue;
            $answered++;
            if (cok_number($option['score'] ?? 0) > 0) $correct++;
            break;
        }
    }
    return $answered > 0 ? $correct : null;
}

/**
 * Преобразует внутреннее значение цвета Люшера в код шаблона КОК.
 * Числовые значения 0–7 поддерживаются для совместимости с уже сохранёнными ответами.
 */
function cok_luscher_color_code($value): ?int {
    $raw = cok_scalar($value);
    if ($raw === null) return null;
    $normalized = mb_strtolower(trim($raw), 'UTF-8');
    $codes = [
        'gray'=>0, 'grey'=>0, 'серый'=>0,
        'blue'=>1, 'синий'=>1,
        'green'=>2, 'зелёный'=>2, 'зеленый'=>2,
        'red'=>3, 'красный'=>3,
        'yellow'=>4, 'жёлтый'=>4, 'желтый'=>4,
        'violet'=>5, 'фиолетовый'=>5,
        'brown'=>6, 'коричневый'=>6,
        'black'=>7, 'чёрный'=>7, 'черный'=>7,
    ];
    if (array_key_exists($normalized, $codes)) return $codes[$normalized];
    if (preg_match('/^[0-7]$/', $normalized)) return (int)$normalized;
    return null;
}

function cok_calculate_andreeva(array $answers): array {
    $definitions = [
        ['column'=>'J','items'=>[2,6,10,14,18,22,26,30,34,38],'reverse'=>[14,30,38]],
        ['column'=>'K','items'=>[4,8,12,16,20,24,28,32,36,40],'reverse'=>[4,20,32]],
        ['column'=>'L','items'=>[1,5,9,13,17,21,25,29,33,37],'reverse'=>[1,9,25,33]],
        ['column'=>'M','items'=>[3,7,11,15,19,23,27,31,35,39],'reverse'=>[]],
    ];
    $scores = [];
    foreach ($definitions as $definition) {
        $sum = 0;
        $missing = 0;
        foreach ($definition['items'] as $number) {
            $raw = $answers['q'.$number] ?? null;
            $value = cok_number($raw);
            if ($value === null || floor($value) !== $value || $value < 1 || $value > 4) {
                $missing++;
                continue;
            }
            $sum += in_array($number, $definition['reverse'], true) ? 5 - (int)$value : (int)$value;
        }
        $scores[] = $missing > 1 ? null : ($missing === 1 ? (float)ceil($sum / 9 * 10) : (float)$sum);
    }
    $integral = in_array(null, $scores, true) ? null : $scores[0] + $scores[1] - $scores[2] - $scores[3];
    return ['scores'=>$scores, 'integral'=>$integral];
}

function cok_calculate_mipt(array $answers): array {
    $definitions = [
        ['items'=>[4,9,11,15,20,23,24,27]],
        ['items'=>[1,3,5,10,14,18,19]],
        ['items'=>[2,7,16,17,21,25,26,30]],
        ['items'=>[6,8,12,13,22,28,29]],
    ];
    $scores = [];
    foreach ($definitions as $definition) {
        $sum = 0;
        foreach ($definition['items'] as $number) {
            $value = cok_number($answers['q'.$number] ?? null);
            if ($value !== null && floor($value) === $value && $value >= 0 && $value <= 3) $sum += (int)$value;
        }
        $scores[] = (float)$sum;
    }
    $all = 0;
    $answered = 0;
    for ($i = 1; $i <= 30; $i++) {
        $value = cok_number($answers['q'.$i] ?? null);
        if ($value !== null && floor($value) === $value && $value >= 0 && $value <= 3) {
            $all += (int)$value;
            $answered++;
        }
    }
    return ['scores'=>$scores, 'overall'=>(float)$all, 'answered'=>$answered];
}

function cok_set_cell(DOMDocument $dom, DOMElement $row, string $column, int $rowNumber, $value, string $ns): void {
    $reference = $column . $rowNumber;
    $cell = null;
    foreach ($row->getElementsByTagNameNS($ns, 'c') as $candidate) {
        if ($candidate instanceof DOMElement && $candidate->getAttribute('r') === $reference) {
            $cell = $candidate;
            break;
        }
    }
    if (!$cell) {
        $cell = $dom->createElementNS($ns, 'c');
        $cell->setAttribute('r', $reference);
        $targetIndex = 0;
        $columnIndex = static function(string $letters): int {
            $n = 0;
            foreach (str_split($letters) as $letter) $n = $n * 26 + (ord($letter) - 64);
            return $n;
        };
        $wanted = $columnIndex($column);
        foreach (iterator_to_array($row->childNodes) as $child) {
            if (!$child instanceof DOMElement || $child->localName !== 'c') continue;
            if (preg_match('/^([A-Z]+)/', $child->getAttribute('r'), $m) && $columnIndex($m[1]) > $wanted) {
                $row->insertBefore($cell, $child);
                break;
            }
        }
        if (!$cell->parentNode) $row->appendChild($cell);
    }
    while ($cell->firstChild) $cell->removeChild($cell->firstChild);
    $cell->removeAttribute('t');
    if ($value === null || $value === '') return;

    if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
        $number = is_numeric($value) ? (float)$value : 0.0;
        $formatted = rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.');
        if ($formatted === '') $formatted = '0';
        $cell->appendChild($dom->createElementNS($ns, 'v', $formatted));
        return;
    }

    $cell->setAttribute('t', 'inlineStr');
    $inline = $dom->createElementNS($ns, 'is');
    $text = $dom->createElementNS($ns, 't');
    $string = (string)$value;
    if (preg_match('/^\s|\s$/u', $string)) $text->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
    $text->appendChild($dom->createTextNode($string));
    $inline->appendChild($text);
    $cell->appendChild($inline);
}

/** Настраивает ширину столбцов и высоту строк по фактическому содержимому листа. */
function cok_autofit_worksheet(string $sheetXml, string $sharedStringsXml = ''): string {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    if (!$dom->loadXML($sheetXml, LIBXML_NONET)) throw new RuntimeException('Invalid worksheet XML for auto-fit');
    $shared = [];
    if ($sharedStringsXml !== '') {
        $sharedDom = new DOMDocument();
        if ($sharedDom->loadXML($sharedStringsXml, LIBXML_NONET)) {
            foreach ($sharedDom->getElementsByTagNameNS($ns, 'si') as $item) {
                $value = '';
                foreach ($item->getElementsByTagNameNS($ns, 't') as $text) $value .= $text->textContent;
                $shared[] = $value;
            }
        }
    }

    $widths = [];
    $sheetData = $dom->getElementsByTagNameNS($ns, 'sheetData')->item(0);
    if (!$sheetData) throw new RuntimeException('Worksheet data not found during auto-fit');
    foreach ($sheetData->getElementsByTagNameNS($ns, 'row') as $row) {
        if (!$row instanceof DOMElement) continue;
        foreach ($row->getElementsByTagNameNS($ns, 'c') as $cell) {
            if (!$cell instanceof DOMElement || !preg_match('/^([A-Z]+)\\d+$/', $cell->getAttribute('r'), $m)) continue;
            $column = $m[1];
            $value = '';
            $inline = $cell->getElementsByTagNameNS($ns, 'is')->item(0);
            if ($inline) {
                foreach ($inline->getElementsByTagNameNS($ns, 't') as $text) $value .= $text->textContent;
            } else {
                $v = $cell->getElementsByTagNameNS($ns, 'v')->item(0);
                if ($v) {
                    $raw = $v->textContent;
                    $value = $cell->getAttribute('t') === 's' ? (string)($shared[(int)$raw] ?? '') : $raw;
                }
            }
            if ($value === '') continue;
            $length = mb_strlen($value, 'UTF-8');
            $widths[$column] = max($widths[$column] ?? 0, $length);
        }
    }

    $columns = [];
    foreach ($widths as $column => $length) {
        $index = 0;
        foreach (str_split($column) as $letter) $index = $index * 26 + ord($letter) - 64;
        $preferred = $index === 1 ? 6.5 : ($index === 2 ? 22.0 : 13.0);
        $columns[$index] = max($preferred, min(34.0, $length + 2.5));
    }
    if (!$columns) return $dom->saveXML();
    ksort($columns);

    $cols = $dom->getElementsByTagNameNS($ns, 'cols')->item(0);
    if (!$cols) {
        $cols = $dom->createElementNS($ns, 'cols');
        $sheetData->parentNode->insertBefore($cols, $sheetData);
    } else {
        while ($cols->firstChild) $cols->removeChild($cols->firstChild);
    }
    foreach ($columns as $index => $width) {
        $col = $dom->createElementNS($ns, 'col');
        $col->setAttribute('min', (string)$index);
        $col->setAttribute('max', (string)$index);
        $col->setAttribute('width', number_format($width, 2, '.', ''));
        $col->setAttribute('customWidth', '1');
        $cols->appendChild($col);
    }

    foreach ($sheetData->getElementsByTagNameNS($ns, 'row') as $row) {
        if (!$row instanceof DOMElement) continue;
        $maxLines = 1;
        foreach ($row->getElementsByTagNameNS($ns, 'c') as $cell) {
            if (!$cell instanceof DOMElement || !preg_match('/^([A-Z]+)\\d+$/', $cell->getAttribute('r'), $m)) continue;
            $column = $m[1];
            $value = '';
            $inline = $cell->getElementsByTagNameNS($ns, 'is')->item(0);
            if ($inline) {
                foreach ($inline->getElementsByTagNameNS($ns, 't') as $text) $value .= $text->textContent;
            } else {
                $v = $cell->getElementsByTagNameNS($ns, 'v')->item(0);
                if ($v) $value = $cell->getAttribute('t') === 's' ? (string)($shared[(int)$v->textContent] ?? '') : $v->textContent;
            }
            if ($value === '') continue;
            $index = 0;
            foreach (str_split($column) as $letter) $index = $index * 26 + ord($letter) - 64;
            $width = $columns[$index] ?? 13.0;
            $lineCount = 0;
            foreach (preg_split('/\\R/u', $value) ?: [$value] as $line) {
                $lineCount += max(1, (int)ceil(mb_strlen($line, 'UTF-8') / max(1, $width - 2)));
            }
            $maxLines = max($maxLines, $lineCount);
        }
        $height = min(409.0, max(22.0, $maxLines * 15.0 + 7.0));
        $row->setAttribute('ht', number_format($height, 2, '.', ''));
        $row->setAttribute('customHeight', '1');
    }
    return $dom->saveXML();
}

/**
 * Для итоговых столбцов социометрии (AK/AL) принудительно задаёт
 * Times New Roman 12 pt и горизонтальное/вертикальное выравнивание по центру.
 * Базовый стиль каждой ячейки клонируется, поэтому сохраняются её границы,
 * заливка и остальные параметры шаблона.
 */
function cok_style_sociometry_totals(string $sheetXml, string $stylesXml): array {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    if (!$dom->loadXML($sheetXml, LIBXML_NONET)) throw new RuntimeException('Invalid worksheet XML for sociometry styling');

    $styles = new DOMDocument();
    $styles->preserveWhiteSpace = false;
    if (!$styles->loadXML($stylesXml, LIBXML_NONET)) throw new RuntimeException('Invalid styles XML for sociometry styling');

    $fonts = $styles->getElementsByTagNameNS($ns, 'fonts')->item(0);
    $cellXfs = $styles->getElementsByTagNameNS($ns, 'cellXfs')->item(0);
    if (!$fonts || !$cellXfs) throw new RuntimeException('Excel font or cell style collection is missing');

    $fontId = $fonts->getElementsByTagNameNS($ns, 'font')->length;
    $font = $styles->createElementNS($ns, 'font');
    $font->appendChild($styles->createElementNS($ns, 'sz'))->setAttribute('val', '12');
    $font->appendChild($styles->createElementNS($ns, 'name'))->setAttribute('val', 'Times New Roman');
    $font->appendChild($styles->createElementNS($ns, 'family'))->setAttribute('val', '2');
    $fonts->appendChild($font);
    $fonts->setAttribute('count', (string)$fonts->getElementsByTagNameNS($ns, 'font')->length);

    $styleMap = [];
    $sheetData = $dom->getElementsByTagNameNS($ns, 'sheetData')->item(0);
    if (!$sheetData) throw new RuntimeException('Worksheet data is missing for sociometry styling');

    foreach ($sheetData->getElementsByTagNameNS($ns, 'row') as $row) {
        if (!$row instanceof DOMElement || (int)$row->getAttribute('r') < 5) continue;
        foreach (['AK', 'AL'] as $column) {
            $cell = null;
            foreach ($row->getElementsByTagNameNS($ns, 'c') as $candidate) {
                if ($candidate instanceof DOMElement && preg_match('/^' . $column . '\\d+$/', $candidate->getAttribute('r'))) {
                    $cell = $candidate;
                    break;
                }
            }
            if (!$cell) continue;
            $baseStyle = $cell->hasAttribute('s') ? (int)$cell->getAttribute('s') : 0;
            if (!isset($styleMap[$baseStyle])) {
                $baseXf = $cellXfs->getElementsByTagNameNS($ns, 'xf')->item($baseStyle);
                if (!$baseXf instanceof DOMElement) throw new RuntimeException('Sociometry base cell style not found');
                $xf = $baseXf->cloneNode(true);
                $xf->setAttribute('fontId', (string)$fontId);
                $xf->setAttribute('applyFont', '1');
                $alignment = null;
                foreach ($xf->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->localName === 'alignment') { $alignment = $child; break; }
                }
                if (!$alignment) {
                    $alignment = $styles->createElementNS($ns, 'alignment');
                    $xf->appendChild($alignment);
                }
                $alignment->setAttribute('horizontal', 'center');
                $alignment->setAttribute('vertical', 'center');
                $xf->setAttribute('applyAlignment', '1');
                $cellXfs->appendChild($xf);
                $styleMap[$baseStyle] = $cellXfs->getElementsByTagNameNS($ns, 'xf')->length - 1;
            }
            $cell->setAttribute('s', (string)$styleMap[$baseStyle]);
        }
    }
    $cellXfs->setAttribute('count', (string)$cellXfs->getElementsByTagNameNS($ns, 'xf')->length);

    return [$dom->saveXML(), $styles->saveXML()];
}

/** Рассчитывает ВК по формуле К. Шипоша из позиций четырёх основных цветов. */
function cok_luscher_vegetative_coefficient(array $positions): ?float {
    foreach (['red', 'yellow', 'blue', 'green'] as $color) {
        if (!isset($positions[$color]) || !is_int($positions[$color]) || $positions[$color] < 1 || $positions[$color] > 8) return null;
    }
    $numerator = 18 - $positions['red'] - $positions['yellow'];
    $denominator = 18 - $positions['blue'] - $positions['green'];
    if ($denominator === 0) return null;
    return round($numerator / $denominator, 2);
}

/** Включает перенос текста и вертикальное выравнивание для стилей ячеек шаблона. */
function cok_enable_wrap_text(string $stylesXml): string {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    if (!$dom->loadXML($stylesXml, LIBXML_NONET)) throw new RuntimeException('Invalid Excel styles XML');
    $cellXfs = $dom->getElementsByTagNameNS($ns, 'cellXfs')->item(0);
    if (!$cellXfs) return $stylesXml;
    foreach ($cellXfs->getElementsByTagNameNS($ns, 'xf') as $xf) {
        if (!$xf instanceof DOMElement) continue;
        $alignment = null;
        foreach ($xf->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'alignment') { $alignment = $child; break; }
        }
        if (!$alignment) {
            $alignment = $dom->createElementNS($ns, 'alignment');
            $insertBefore = null;
            foreach ($xf->childNodes as $child) {
                if ($child instanceof DOMElement && in_array($child->localName, ['protection', 'extLst'], true)) {
                    $insertBefore = $child;
                    break;
                }
            }
            if ($insertBefore) $xf->insertBefore($alignment, $insertBefore);
            else $xf->appendChild($alignment);
        }
        $alignment->setAttribute('wrapText', '1');
        if (!$alignment->hasAttribute('vertical')) $alignment->setAttribute('vertical', 'center');
        $xf->setAttribute('applyAlignment', '1');
    }
    return $dom->saveXML();
}

/**
 * Применяет цветовую маркировку к строкам экспорта:
 * жёлтая фамилия — ученик не участвовал ни в одной методике сессии;
 * зелёный/красный — только итоговые баллы с известными критериями интерпретации.
 * Средние результаты и показатели без подтверждённых порогов остаются без заливки.
 */
function cok_style_participation_and_results(string $sheetXml, string $stylesXml, array $participatedStudents, array $roster, array $valuesByStudent, string $className, array $miptCompleteStudents = []): array {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    if (!$dom->loadXML($sheetXml, LIBXML_NONET)) throw new RuntimeException('Invalid worksheet XML for result highlighting');

    $styles = new DOMDocument();
    $styles->preserveWhiteSpace = false;
    if (!$styles->loadXML($stylesXml, LIBXML_NONET)) throw new RuntimeException('Invalid styles XML for result highlighting');

    $fills = $styles->getElementsByTagNameNS($ns, 'fills')->item(0);
    $cellXfs = $styles->getElementsByTagNameNS($ns, 'cellXfs')->item(0);
    if (!$fills || !$cellXfs) throw new RuntimeException('Excel fills or cell styles collection is missing');

    $fillIds = [];
    foreach (['yellow'=>'FFFFF2CC', 'green'=>'FFE2F0D9', 'red'=>'FFFCE4D6'] as $name=>$rgb) {
        $fillId = $fills->getElementsByTagNameNS($ns, 'fill')->length;
        $fill = $styles->createElementNS($ns, 'fill');
        $pattern = $styles->createElementNS($ns, 'patternFill');
        $pattern->setAttribute('patternType', 'solid');
        $fg = $styles->createElementNS($ns, 'fgColor');
        $fg->setAttribute('rgb', $rgb);
        $bg = $styles->createElementNS($ns, 'bgColor');
        $bg->setAttribute('indexed', '64');
        $pattern->appendChild($fg);
        $pattern->appendChild($bg);
        $fill->appendChild($pattern);
        $fills->appendChild($fill);
        $fillIds[$name] = $fillId;
    }
    $fills->setAttribute('count', (string)$fills->getElementsByTagNameNS($ns, 'fill')->length);

    $styleMap = [];
    $styleFor = static function(DOMDocument $styles, DOMElement $cellXfs, int $baseStyle, int $fillId) use (&$styleMap, $ns): int {
        $key = $baseStyle . ':' . $fillId;
        if (isset($styleMap[$key])) return $styleMap[$key];
        $baseXf = $cellXfs->getElementsByTagNameNS($ns, 'xf')->item($baseStyle);
        if (!$baseXf instanceof DOMElement) throw new RuntimeException('Base Excel cell style not found for result highlighting');
        $xf = $baseXf->cloneNode(true);
        $xf->setAttribute('fillId', (string)$fillId);
        $xf->setAttribute('applyFill', '1');
        $cellXfs->appendChild($xf);
        $styleMap[$key] = $cellXfs->getElementsByTagNameNS($ns, 'xf')->length - 1;
        return $styleMap[$key];
    };

    $rowToStudent = [];
    foreach ($roster as $index=>$student) $rowToStudent[5 + $index] = (int)$student['id'];

    // Три ученика с наибольшим числом положительных выборов и три
    // с наибольшим числом отрицательных выборов выделяются отдельно.
    $positiveTotals = [];
    $negativeTotals = [];
    foreach ($roster as $student) {
        $studentId = (int)$student['id'];
        $positive = cok_number($valuesByStudent[$studentId]['AK'] ?? null) ?? 0.0;
        $negative = cok_number($valuesByStudent[$studentId]['AL'] ?? null) ?? 0.0;
        if ($positive > 0) $positiveTotals[$studentId] = $positive;
        if ($negative > 0) $negativeTotals[$studentId] = $negative;
    }
    arsort($positiveTotals, SORT_NUMERIC);
    arsort($negativeTotals, SORT_NUMERIC);
    $leaderIds = array_slice(array_keys($positiveTotals), 0, 3);
    $outsiderIds = array_slice(array_keys($negativeTotals), 0, 3);
    $leaderIds = array_fill_keys($leaderIds, true);
    $outsiderIds = array_fill_keys($outsiderIds, true);

    $sheetData = $dom->getElementsByTagNameNS($ns, 'sheetData')->item(0);
    if (!$sheetData) throw new RuntimeException('Worksheet data missing for result highlighting');

    foreach ($sheetData->getElementsByTagNameNS($ns, 'row') as $row) {
        if (!$row instanceof DOMElement) continue;
        $rowNumber = (int)$row->getAttribute('r');
        if ($rowNumber < 5 || !isset($rowToStudent[$rowNumber])) continue;
        $studentId = $rowToStudent[$rowNumber];

        foreach ($row->getElementsByTagNameNS($ns, 'c') as $cell) {
            if (!$cell instanceof DOMElement || !preg_match('/^([A-Z]+)\d+$/', $cell->getAttribute('r'), $m)) continue;
            $column = $m[1];
            $baseStyle = $cell->hasAttribute('s') ? (int)$cell->getAttribute('s') : 0;

            if ($column === 'B' && empty($participatedStudents[$studentId])) {
                $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['yellow']));
                continue;
            }

            $valueNode = $cell->getElementsByTagNameNS($ns, 'v')->item(0);
            if (!$valueNode) continue;
            $score = cok_number($valueNode->textContent);
            if ($score === null) continue;

            // «Дерево с человечками» (Д. Лампен, адаптация Л. П. Пономаренко):
            // подсвечиваем только позиции с относительно однозначной трактовкой.
            // Зелёный — ресурсы/комфорт/общительность; красный — возможные сигналы
            // для дополнительного внимания. Это визуальные ориентиры, не диагноз.
            // Позиции 4, 9, 16, 17 и 20 оставляем без заливки из-за неоднозначности
            // или необходимости индивидуального контекста.
            if (($column === 'AM' || $column === 'AN') && $score >= 1 && $score <= 21 && floor($score) === $score) {
                $treePosition = (int)$score;
                $treeGreenPositions = [1, 2, 3, 6, 7, 10, 11, 12, 15, 18, 19];
                $treeRedPositions = [5, 8, 13, 14, 21];
                if (in_array($treePosition, $treeGreenPositions, true)) {
                    $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['green']));
                } elseif (in_array($treePosition, $treeRedPositions, true)) {
                    $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['red']));
                }
            }

            // Вегетативный коэффициент Люшера: 1,0–1,5 — условная зона
            // оптимальной мобилизованности; <0,5 и >1,5 — крайние значения.
            if ($column === 'W' && $score >= 0) {
                if ($score >= 1.0 && $score <= 1.5) {
                    $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['green']));
                } elseif ($score < 0.5 || $score > 1.5) {
                    $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['red']));
                }
            }

            // Социометрия: лидерство — максимум положительных выборов,
            // аутсайдеры — максимум отрицательных. Нулевые значения не выделяем.
            if ($column === 'AK' && isset($leaderIds[$studentId])) {
                $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['green']));
            } elseif ($column === 'AL' && isset($outsiderIds[$studentId])) {
                $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['red']));
            }

            // Равен: в этой конфигурации в тест включены серии B–E (48 заданий),
            // поэтому оцениваем долю правильных ответов от реально предъявленных
            // заданий, а не делим на 60 и не штрафуем за отсутствующую серию A.
            // Для 11 класса используем процентную шкалу старших подростков:
            // 75% и выше — высокий результат; до 24% — низкий;
            // 25–74% — средний диапазон без заливки.
            if ($column === 'H' && preg_match('/(?:^|\\D)(?:10|11)(?:\\D|$)/u', $className) === 1 && $score >= 0 && $score <= 48) {
                $ravenPercent = ($score / 48) * 100;
                if ($ravenPercent >= 75) {
                    $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['green']));
                } elseif ($ravenPercent <= 24) {
                    $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['red']));
                }
            }

            // Андреева: интегральный показатель от -60 до +60.
            // 29–60 — высокий/очень высокий уровень мотивации (зелёный);
            // -60…12 — низкий/очень низкий (красный); 13–28 — средний (без заливки).
            if ($column === 'N' && $score >= -60 && $score <= 60) {
                if ($score >= 29) $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['green']));
                elseif ($score <= 12) $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['red']));
            }

            // Спилбергер СТ: 20–30 — низкая тревожность (зелёный),
            // 31–45 — умеренная (без заливки), 46–80 — высокая (красный).
            if ($column === 'O' && $score >= 20 && $score <= 80) {
                if ($score <= 30) $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['green']));
                elseif ($score >= 46) $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['red']));
            }

            // МИПТ Хван—Зайцева: условная процентная маркировка общего балла
            // (30 вопросов × 3 балла = 90). Цвет ставится только при всех 30 ответах:
            // до 24% включительно (0–21) — ниже выраженность тревожности;
            // от 75% (68–90) — выше выраженность; середина остаётся без заливки.
            // Это наглядное сравнение в рамках класса, не нормативные границы методики.
            if ($column === 'T' && isset($miptCompleteStudents[$studentId]) && $score >= 0 && $score <= 90) {
                $miptPercent = ($score / 90) * 100;
                if ($miptPercent >= 75) {
                    $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['red']));
                } elseif ($miptPercent <= 24) {
                    $cell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['green']));
                }
            }
            // Люшер: первые две позиции неблагоприятны при наличии серого
            // или чёрного; последние две — если обе заняты цветами, отличными
            // от серого и чёрного. Это маркер для обсуждения, не диагноз.
        }

        // U и V — текстовые пары кодов цветов, поэтому проверяем их отдельно.
        foreach (['U', 'V'] as $luscherColumn) {
            $luscherCell = null;
            foreach ($row->getElementsByTagNameNS($ns, 'c') as $candidate) {
                if ($candidate instanceof DOMElement && preg_match('/^' . $luscherColumn . '\\d+$/', $candidate->getAttribute('r'))) {
                    $luscherCell = $candidate;
                    break;
                }
            }
            if (!$luscherCell) continue;
            $textValue = '';
            foreach ($luscherCell->getElementsByTagNameNS($ns, 't') as $textNode) $textValue .= $textNode->textContent;
            preg_match_all('/[0-7]/', $textValue, $matches);
            $colorCodes = array_map('intval', $matches[0] ?? []);
            $isWarning = false;
            if ($luscherColumn === 'U' && count($colorCodes) === 2) {
                $isWarning = in_array(0, $colorCodes, true) || in_array(7, $colorCodes, true);
            } elseif ($luscherColumn === 'V' && count($colorCodes) === 2) {
                $isWarning = count(array_filter($colorCodes, static fn($code) => $code !== 0 && $code !== 7)) === 2;
            }
            if ($isWarning) {
                $baseStyle = $luscherCell->hasAttribute('s') ? (int)$luscherCell->getAttribute('s') : 0;
                $luscherCell->setAttribute('s', (string)$styleFor($styles, $cellXfs, $baseStyle, $fillIds['red']));
            }
        }
    }

    $cellXfs->setAttribute('count', (string)$cellXfs->getElementsByTagNameNS($ns, 'xf')->length);
    return [$dom->saveXML(), $styles->saveXML()];
}

/**
 * Добавляет под таблицей интерпретации в виде двухколоночной таблицы:
 * цветная отметка слева, пояснение справа. Фразы «зелёная отметка» и
 * «красная отметка» выводятся полужирным rich-text форматированием Excel.
 *
 * Важно: mergeCells вставляется в предусмотренную OOXML позицию, а не сразу
 * после sheetData — нарушение порядка элементов делает XLSX повреждённым.
 */
function cok_append_interpretation_legend(string $sheetXml, string $stylesXml): array {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    if (!$dom->loadXML($sheetXml, LIBXML_NONET)) throw new RuntimeException('Invalid worksheet XML for interpretation legend');

    $styles = new DOMDocument();
    $styles->preserveWhiteSpace = false;
    if (!$styles->loadXML($stylesXml, LIBXML_NONET)) throw new RuntimeException('Invalid styles XML for interpretation legend');

    $sheetData = $dom->getElementsByTagNameNS($ns, 'sheetData')->item(0);
    $fills = $styles->getElementsByTagNameNS($ns, 'fills')->item(0);
    $fonts = $styles->getElementsByTagNameNS($ns, 'fonts')->item(0);
    $cellXfs = $styles->getElementsByTagNameNS($ns, 'cellXfs')->item(0);
    if (!$sheetData || !$fills || !$fonts || !$cellXfs) throw new RuntimeException('Excel structures are missing for interpretation legend');

    $fillIds = [];
    $fillIndex = 0;
    foreach ($fills->getElementsByTagNameNS($ns, 'fill') as $fill) {
        foreach ($fill->getElementsByTagNameNS($ns, 'fgColor') as $color) {
            $rgb = strtoupper($color->getAttribute('rgb'));
            if ($rgb === 'FFE2F0D9') $fillIds['green'] = $fillIndex;
            elseif ($rgb === 'FFFCE4D6') $fillIds['red'] = $fillIndex;
            elseif ($rgb === 'FFFFF2CC') $fillIds['yellow'] = $fillIndex;
        }
        $fillIndex++;
    }
    if (!isset($fillIds['green'], $fillIds['red'], $fillIds['yellow'])) {
        throw new RuntimeException('Highlight fills are missing for interpretation legend');
    }

    $fontsList = $fonts->getElementsByTagNameNS($ns, 'font');
    $fontId = $fontsList->length;
    $baseFont = $fontsList->item(0);
    if (!$baseFont instanceof DOMElement) throw new RuntimeException('Base Excel font is missing');
    $boldFont = $baseFont->cloneNode(true);
    if (!$boldFont->getElementsByTagNameNS($ns, 'b')->length) {
        $bold = $styles->createElementNS($ns, 'b');
        $fontOrder = [
            'name'=>0, 'charset'=>1, 'family'=>2, 'b'=>3, 'i'=>4, 'strike'=>5,
            'outline'=>6, 'shadow'=>7, 'condense'=>8, 'extend'=>9, 'color'=>10,
            'sz'=>11, 'u'=>12, 'vertAlign'=>13, 'scheme'=>14, 'extLst'=>15
        ];
        $insertBefore = null;
        foreach ($boldFont->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            if (($fontOrder[$child->localName] ?? 999) > 3) {
                $insertBefore = $child;
                break;
            }
        }
        if ($insertBefore) $boldFont->insertBefore($bold, $insertBefore);
        else $boldFont->appendChild($bold);
    }
    $fonts->appendChild($boldFont);
    $fonts->setAttribute('count', (string)$fonts->getElementsByTagNameNS($ns, 'font')->length);

    $addStyle = static function(?int $fillId = null, bool $bold = false) use ($styles, $cellXfs, $ns, $fontId): int {
        $base = $cellXfs->getElementsByTagNameNS($ns, 'xf')->item(0);
        if (!$base instanceof DOMElement) throw new RuntimeException('Base Excel style is missing');
        $xf = $base->cloneNode(true);
        if ($fillId !== null) {
            $xf->setAttribute('fillId', (string)$fillId);
            $xf->setAttribute('applyFill', '1');
        }
        if ($bold) {
            $xf->setAttribute('fontId', (string)$fontId);
            $xf->setAttribute('applyFont', '1');
        }
        $alignment = $xf->getElementsByTagNameNS($ns, 'alignment')->item(0);
        if (!$alignment) {
            $alignment = $styles->createElementNS($ns, 'alignment');
            $insertBefore = null;
            foreach ($xf->childNodes as $child) {
                if ($child instanceof DOMElement && in_array($child->localName, ['protection', 'extLst'], true)) {
                    $insertBefore = $child;
                    break;
                }
            }
            if ($insertBefore) $xf->insertBefore($alignment, $insertBefore);
            else $xf->appendChild($alignment);
        }
        $alignment->setAttribute('vertical', 'center');
        $alignment->setAttribute('wrapText', '1');
        $cellXfs->appendChild($xf);
        return $cellXfs->getElementsByTagNameNS($ns, 'xf')->length - 1;
    };

    $textStyle = $addStyle();
    $greenStyle = $addStyle((int)$fillIds['green']);
    $redStyle = $addStyle((int)$fillIds['red']);
    $yellowStyle = $addStyle((int)$fillIds['yellow']);
    $cellXfs->setAttribute('count', (string)$cellXfs->getElementsByTagNameNS($ns, 'xf')->length);

    $lastRow = 4;
    foreach ($sheetData->getElementsByTagNameNS($ns, 'row') as $row) {
        if ($row instanceof DOMElement) $lastRow = max($lastRow, (int)$row->getAttribute('r'));
    }

    // По спецификации SpreadsheetML mergeCells располагается после customSheetViews
    // и перед phoneticPr/conditionalFormatting/dataValidations и остальными блоками.
    $mergeCells = $dom->getElementsByTagNameNS($ns, 'mergeCells')->item(0);
    if (!$mergeCells) $mergeCells = $dom->createElementNS($ns, 'mergeCells');
    // Переставляем существующий блок в правильное место тоже: это сохраняет
    // старые объединения шаблона, но исключает некорректный порядок XML-узлов.
    if ($mergeCells->parentNode) $mergeCells->parentNode->removeChild($mergeCells);
    {
        $order = [
            'sheetPr'=>0, 'dimension'=>1, 'sheetViews'=>2, 'sheetFormatPr'=>3,
            'cols'=>4, 'sheetData'=>5, 'sheetCalcPr'=>6, 'sheetProtection'=>7,
            'protectedRanges'=>8, 'scenarios'=>9, 'autoFilter'=>10, 'sortState'=>11,
            'dataConsolidate'=>12, 'customSheetViews'=>13, 'mergeCells'=>14,
            'phoneticPr'=>15, 'conditionalFormatting'=>16, 'dataValidations'=>17,
            'hyperlinks'=>18, 'printOptions'=>19, 'pageMargins'=>20, 'pageSetup'=>21,
            'headerFooter'=>22, 'rowBreaks'=>23, 'colBreaks'=>24, 'customProperties'=>25,
            'cellWatches'=>26, 'ignoredErrors'=>27, 'smartTags'=>28, 'drawing'=>29,
            'legacyDrawing'=>30, 'legacyDrawingHF'=>31, 'picture'=>32, 'oleObjects'=>33,
            'controls'=>34, 'webPublishItems'=>35, 'tableParts'=>36, 'extLst'=>37
        ];
        $insertBefore = null;
        foreach ($dom->documentElement->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            $rank = $order[$child->localName] ?? 999;
            if ($rank > 14) { $insertBefore = $child; break; }
        }
        if ($insertBefore) $dom->documentElement->insertBefore($mergeCells, $insertBefore);
        else $dom->documentElement->appendChild($mergeCells);
    }

    $appendTextNode = static function(DOMElement $parent, string $value) use ($dom, $ns): void {
        $text = $dom->createElementNS($ns, 't');
        if (preg_match('/^\s|\s$/u', $value)) {
            $text->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        }
        $text->appendChild($dom->createTextNode($value));
        $parent->appendChild($text);
    };

    $appendInlineCell = static function(DOMElement $row, string $reference, string $value, int $styleId, bool $boldKeywords = false) use ($dom, $ns, $appendTextNode): void {
        $cell = $dom->createElementNS($ns, 'c');
        $cell->setAttribute('r', $reference);
        $cell->setAttribute('s', (string)$styleId);
        $cell->setAttribute('t', 'inlineStr');
        $inline = $dom->createElementNS($ns, 'is');

        if ($boldKeywords && preg_match_all('/зелёная отметка|красная отметка/iu', $value, $matches, PREG_OFFSET_CAPTURE)) {
            $offset = 0;
            foreach ($matches[0] as [$phrase, $position]) {
                $before = substr($value, $offset, $position - $offset);
                if ($before !== '') {
                    $run = $dom->createElementNS($ns, 'r');
                    $appendTextNode($run, $before);
                    $inline->appendChild($run);
                }
                $run = $dom->createElementNS($ns, 'r');
                $runProperties = $dom->createElementNS($ns, 'rPr');
                $runProperties->appendChild($dom->createElementNS($ns, 'b'));
                $run->appendChild($runProperties);
                $appendTextNode($run, $phrase);
                $inline->appendChild($run);
                $offset = $position + strlen($phrase);
            }
            $tail = substr($value, $offset);
            if ($tail !== '') {
                $run = $dom->createElementNS($ns, 'r');
                $appendTextNode($run, $tail);
                $inline->appendChild($run);
            }
        } else {
            $appendTextNode($inline, $value);
        }

        $cell->appendChild($inline);
        $row->appendChild($cell);
    };

    $entries = [
        ['marker'=>'yellow', 'text'=>'Жёлтая отметка в столбце «ФИО»: нет ответа ученика ни по одной методике, включённой в это фронтальное тестирование.'],
        ['marker'=>'green', 'text'=>'Социометрия: Итог (+) зелёная отметка — три наибольших значения положительных выборов в классе (больше входящих симпатий); зелёный показывает относительное положение, а не норматив.'],
        ['marker'=>'red', 'text'=>'Социометрия: Итог (-) красная отметка — три наибольших значения отрицательных выборов в классе (больше входящих отрицательных выборов); это повод проверить контекст, не ярлык ребёнка.'],
        ['marker'=>null, 'text'=>'Тест Равена, столбец Сумма баллов: зелёная отметка — 75% и более правильных ответов из 48 заданий; красная отметка — 24% и менее; промежуточные значения без заливки.'],
        ['marker'=>'green', 'text'=>'Мотивация учения Андреевой, N: зелёная отметка — интегральный показатель 29–60 (высокий/очень высокий); 13–28 — средний диапазон без заливки.'],
        ['marker'=>'red', 'text'=>'Мотивация учения Андреевой, N: красная отметка — показатель от −60 до 12 (низкий/очень низкий по используемой шкале).'],
        ['marker'=>'green', 'text'=>'Ситуативная тревожность Спилбергера, O: зелёная отметка — 20–30 (низкий уровень); 31–45 — умеренный диапазон без заливки.'],
        ['marker'=>'red', 'text'=>'Ситуативная тревожность Спилбергера, O: красная отметка — 46–80 (высокий уровень по используемой шкале).'],
        ['marker'=>null, 'text'=>'МИПТ Хван—Зайцева, T: зелёная отметка — 0–21 балл (до 24% от максимума); красная отметка — 68–90 баллов (от 75%). Подсветка только при наличии всех 30 ответов; границы условные, не официальные нормы.'],
        ['marker'=>'green', 'text'=>'Тест Люшера, W: зелёная отметка — вегетативный коэффициент 1,0–1,5, условная зона оптимальной мобилизованности в принятом алгоритме обработки.'],
        ['marker'=>'red', 'text'=>'Тест Люшера, W: красная отметка — коэффициент ниже 0,5 или выше 1,5; крайние значения требуют осторожной контекстной оценки.'],
        ['marker'=>'red', 'text'=>'Тест Люшера, U/V: U красная отметка, если среди двух первых цветов есть серый или чёрный; V красный, если оба последних цвета не серый и не чёрный. Это ориентир для беседы, не диагноз.'],
        ['marker'=>'green', 'text'=>'«Дерево с человечками», AM — настоящее, AN — желаемое: зелёная отметка — позиции 1, 2, 3, 6, 7, 10, 11, 12, 15, 18, 19 (ресурсы, активность, комфорт или общение по ключу).'],
        ['marker'=>'red', 'text'=>'«Дерево с человечками», AM — настоящее, AN — желаемое: красная отметка — позиции 5, 8, 13, 14, 21 (возможные сигналы утомления, отстранённости или тревоги; требуют уточнения у ребёнка).'],
        ['marker'=>null, 'text'=>'В «Дереве с человечками» позиции 4, 9, 16, 17 и 20 оставлены без заливки: их трактовка неоднозначна или зависит от контекста.'],
        ['marker'=>null, 'text'=>'Важно: цвета помогают быстро заметить результаты для дополнительного внимания. Они не являются диагнозом и не заменяют беседу, наблюдение и комплексную оценку психолога.'],
    ];

    foreach ($entries as $entry) {
        $lastRow++;
        $row = $dom->createElementNS($ns, 'row');
        $row->setAttribute('r', (string)$lastRow);
        $row->setAttribute('ht', '36');
        $row->setAttribute('customHeight', '1');

        $markerStyle = match ($entry['marker']) {
            'green' => $greenStyle,
            'red' => $redStyle,
            'yellow' => $yellowStyle,
            default => $textStyle,
        };
        $appendInlineCell($row, 'A' . $lastRow, $entry['marker'] === null ? '' : ' ', $markerStyle);
        $appendInlineCell($row, 'B' . $lastRow, $entry['text'], $textStyle, true);
        $sheetData->appendChild($row);

        $merge = $dom->createElementNS($ns, 'mergeCell');
        $merge->setAttribute('ref', 'B' . $lastRow . ':AQ' . $lastRow);
        $mergeCells->appendChild($merge);
    }

    $mergeCells->setAttribute('count', (string)$mergeCells->getElementsByTagNameNS($ns, 'mergeCell')->length);
    $dimension = $dom->getElementsByTagNameNS($ns, 'dimension')->item(0);
    if ($dimension instanceof DOMElement) $dimension->setAttribute('ref', 'A1:AQ' . $lastRow);

    $result = $dom->saveXML();
    $check = new DOMDocument();
    if (!$check->loadXML($result, LIBXML_NONET)) throw new RuntimeException('Generated interpretation legend XML is invalid');
    return [$result, $styles->saveXML()];
}

function cok_clean_template_sheet(string $xml, string $className, array $roster, array $valuesByStudent, array $participatedStudents = []): string {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    $dom->formatOutput = false;
    if (!$dom->loadXML($xml, LIBXML_NONET)) throw new RuntimeException('Invalid Excel worksheet XML');

    $sheetData = $dom->getElementsByTagNameNS($ns, 'sheetData')->item(0);
    if (!$sheetData) throw new RuntimeException('Excel worksheet data not found');

    $rowTemplates = [];
    foreach ($sheetData->getElementsByTagNameNS($ns, 'row') as $existingRow) {
        if (!$existingRow instanceof DOMElement) continue;
        $number = (int)$existingRow->getAttribute('r');
        if ($number === 5 || $number === 6) $rowTemplates[$number] = $existingRow->cloneNode(true);
    }
    if (!isset($rowTemplates[5]) || !isset($rowTemplates[6])) throw new RuntimeException('Excel data-row styles not found');

    foreach (iterator_to_array($sheetData->childNodes) as $child) {
        if ($child instanceof DOMElement && $child->localName === 'row' && (int)$child->getAttribute('r') > 4) {
            $sheetData->removeChild($child);
        }
    }

    $headerRow = null;
    foreach ($sheetData->getElementsByTagNameNS($ns, 'row') as $existingRow) {
        if ($existingRow instanceof DOMElement && (int)$existingRow->getAttribute('r') === 4) {
            $headerRow = $existingRow;
            break;
        }
    }
    if ($headerRow) cok_set_cell($dom, $headerRow, 'A', 4, $className, $ns);

    $rowNumber = 5;
    foreach ($roster as $index => $student) {
        $templateNumber = $index === 0 ? 5 : 6;
        /** @var DOMElement $row */
        $row = $rowTemplates[$templateNumber]->cloneNode(true);
        $row->setAttribute('r', (string)$rowNumber);
        foreach ($row->getElementsByTagNameNS($ns, 'c') as $cell) {
            if (!$cell instanceof DOMElement) continue;
            if (preg_match('/^([A-Z]+)\d+$/', $cell->getAttribute('r'), $m)) $cell->setAttribute('r', $m[1] . $rowNumber);
            while ($cell->firstChild) $cell->removeChild($cell->firstChild);
            $cell->removeAttribute('t');
        }

        $studentId = (int)$student['id'];
        $values = $valuesByStudent[$studentId] ?? [];
        cok_set_cell($dom, $row, 'A', $rowNumber, $index + 1, $ns);
        cok_set_cell($dom, $row, 'B', $rowNumber, cok_student_short_name($student['display_name'] ?? ''), $ns);
        foreach ($values as $column => $value) cok_set_cell($dom, $row, (string)$column, $rowNumber, $value, $ns);
        $sheetData->appendChild($row);
        $rowNumber++;
    }

    $lastRow = max(4, $rowNumber - 1);
    $dimension = $dom->getElementsByTagNameNS($ns, 'dimension')->item(0);
    if ($dimension instanceof DOMElement) $dimension->setAttribute('ref', 'A1:AQ' . $lastRow);

    $merges = $dom->getElementsByTagNameNS($ns, 'mergeCells')->item(0);
    if ($merges) {
        foreach (iterator_to_array($merges->getElementsByTagNameNS($ns, 'mergeCell')) as $merge) {
            if (!$merge instanceof DOMElement) continue;
            if (preg_match('/\d+$/', $merge->getAttribute('ref'), $m) && (int)$m[0] > 4) $merges->removeChild($merge);
        }
        $merges->setAttribute('count', (string)$merges->getElementsByTagNameNS($ns, 'mergeCell')->length);
    }
    return $dom->saveXML();
}

function cok_keep_first_worksheet(string $xml): string {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    if (!$dom->loadXML($xml, LIBXML_NONET)) throw new RuntimeException('Invalid Excel workbook XML');
    $sheets = $dom->getElementsByTagNameNS($ns, 'sheets')->item(0);
    if (!$sheets) throw new RuntimeException('Excel workbook sheets not found');
    $first = null;
    foreach (iterator_to_array($sheets->getElementsByTagNameNS($ns, 'sheet')) as $sheet) {
        if (!$sheet instanceof DOMElement) continue;
        if ($first === null) {
            $first = $sheet;
            $first->setAttribute('name', 'КОК');
        } else {
            $sheets->removeChild($sheet);
        }
    }
    foreach ($dom->getElementsByTagNameNS($ns, 'workbookView') as $view) {
        if ($view instanceof DOMElement) $view->setAttribute('activeTab', '0');
    }
    return $dom->saveXML();
}

/**
 * Просит Excel пересчитать формулы при открытии после удаления устаревшего calcChain.
 */
function cok_force_full_recalculation(string $xml): string {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    if (!$dom->loadXML($xml, LIBXML_NONET)) throw new RuntimeException('Invalid workbook XML for calculation settings');
    $root = $dom->documentElement;
    $calcPr = $dom->getElementsByTagNameNS($ns, 'calcPr')->item(0);
    if (!$calcPr instanceof DOMElement) {
        $calcPr = $dom->createElementNS($ns, 'calcPr');
        $insertBefore = null;
        $followingElements = ['oleSize', 'customWorkbookViews', 'pivotCaches', 'smartTagPr', 'webPublishing', 'fileRecoveryPr', 'webPublishObjects', 'extLst'];
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && in_array($child->localName, $followingElements, true)) {
                $insertBefore = $child;
                break;
            }
        }
        if ($insertBefore) $root->insertBefore($calcPr, $insertBefore);
        else $root->appendChild($calcPr);
    }
    $calcPr->setAttribute('calcMode', 'auto');
    $calcPr->setAttribute('fullCalcOnLoad', '1');
    $calcPr->setAttribute('forceFullCalc', '1');
    return $dom->saveXML();
}

function cok_keep_first_sheet_relationship(string $xml, string $keepId): string {
    $ns = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    if (!$dom->loadXML($xml, LIBXML_NONET)) throw new RuntimeException('Invalid Excel relationship XML');
    $root = $dom->documentElement;
    foreach (iterator_to_array($root->getElementsByTagNameNS($ns, 'Relationship')) as $rel) {
        if (!$rel instanceof DOMElement) continue;
        $type = $rel->getAttribute('Type');
        if (str_ends_with($type, '/worksheet') && $rel->getAttribute('Id') !== $keepId) {
            $root->removeChild($rel);
            continue;
        }
        // The exported worksheet is rebuilt, so the template's calculation chain is stale.
        if (str_ends_with($type, '/calcChain')) $root->removeChild($rel);
    }
    return $dom->saveXML();
}

function cok_remove_extra_sheet_content_types(string $xml): string {
    $ns = 'http://schemas.openxmlformats.org/package/2006/content-types';
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    if (!$dom->loadXML($xml, LIBXML_NONET)) throw new RuntimeException('Invalid Excel content types XML');
    $root = $dom->documentElement;
    foreach (iterator_to_array($root->getElementsByTagNameNS($ns, 'Override')) as $override) {
        if (!$override instanceof DOMElement) continue;
        $partName = $override->getAttribute('PartName');
        if (preg_match('#^/xl/worksheets/sheet[2-9][0-9]*\.xml$#', $partName)
            || $partName === '/xl/calcChain.xml') $root->removeChild($override);
    }
    return $dom->saveXML();
}

function cok_andreeva_for_response(array $response): array {
    return cok_calculate_andreeva(is_array($response['answers'] ?? null) ? $response['answers'] : []);
}

try {
    psyspace_require_method('GET');
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');
    if (!psyspace_user_has_permission($pdo, $user, 'diagnostics.view') && !psyspace_user_has_permission($pdo, $user, 'diagnostics.manage')) {
        psyspace_json(['ok'=>false,'error'=>'forbidden'], 403);
    }

    $classId = filter_var($_GET['class_id'] ?? null, FILTER_VALIDATE_INT);
    $sessionId = filter_var($_GET['session_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$classId || $classId < 1 || !$sessionId || $sessionId < 1) psyspace_json(['ok'=>false,'error'=>'invalid_input'], 400);
    psyspace_require_class_access($pdo, $user, (int)$classId);

    $front = $pdo->prepare('SELECT id,class_id,title,status FROM front_test_sessions WHERE id=:id AND class_id=:class_id LIMIT 1');
    $front->execute(['id'=>(int)$sessionId,'class_id'=>(int)$classId]);
    $frontSession = $front->fetch(PDO::FETCH_ASSOC);
    if (!$frontSession) psyspace_json(['ok'=>false,'error'=>'not_found'], 404);

    $classQuery = $pdo->prepare('SELECT name FROM classes WHERE id=:id AND is_active=1 LIMIT 1');
    $classQuery->execute(['id'=>(int)$classId]);
    $className = (string)($classQuery->fetchColumn() ?: ('Класс ' . (int)$classId));

    $rosterQuery = $pdo->prepare('SELECT s.id,s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=:class_id ORDER BY s.display_name');
    $rosterQuery->execute(['class_id'=>(int)$classId]);
    $roster = $rosterQuery->fetchAll(PDO::FETCH_ASSOC);
    if (!$roster) psyspace_json(['ok'=>false,'error'=>'empty_class'], 409);

    $valuesByStudent = [];
    $participatedStudents = [];
    $miptCompleteStudents = [];
    foreach ($roster as $student) $valuesByStudent[(int)$student['id']] = [];

    $linksQuery = $pdo->prepare('SELECT fm.method_key,fm.method_session_id,COALESCE(ss.title,ms.title) AS session_title FROM front_test_methods fm LEFT JOIN sociometry_sessions ss ON fm.method_key=\'sociometry\' AND ss.id=fm.method_session_id LEFT JOIN method_test_sessions ms ON fm.method_key<>\'sociometry\' AND ms.id=fm.method_session_id WHERE fm.front_session_id=:id ORDER BY fm.sort_order');
    $linksQuery->execute(['id'=>(int)$sessionId]);
    $methodLinks = $linksQuery->fetchAll(PDO::FETCH_ASSOC);

    $methodByKey = [];
    foreach ($methodLinks as $link) {
        $key = (string)$link['method_key'];
        $childId = (int)$link['method_session_id'];
        if ($childId < 1) continue;
        if ($key === 'sociometry') {
            $childCheck = $pdo->prepare('SELECT id FROM sociometry_sessions WHERE id=:id AND class_id=:class_id LIMIT 1');
            $childCheck->execute(['id'=>$childId,'class_id'=>(int)$classId]);
        } else {
            $childCheck = $pdo->prepare('SELECT id FROM method_test_sessions WHERE id=:id AND class_id=:class_id LIMIT 1');
            $childCheck->execute(['id'=>$childId,'class_id'=>(int)$classId]);
        }
        if (!$childCheck->fetchColumn()) continue;

        if ($key === 'sociometry') {
            $sociometryParticipantsQuery = $pdo->prepare('SELECT DISTINCT student_id FROM sociometry_responses WHERE session_id=:id');
            $sociometryParticipantsQuery->execute(['id'=>$childId]);
            $sociometryParticipantIds = array_map('intval', $sociometryParticipantsQuery->fetchAll(PDO::FETCH_COLUMN));
            foreach ($sociometryParticipantIds as $participantId) {
                if (isset($valuesByStudent[$participantId])) $participatedStudents[$participantId] = true;
            }
            $hasSociometryResponses = count($sociometryParticipantIds) > 0;
            $choiceQuery = $pdo->prepare('SELECT ch.question_code,ch.chosen_student_id FROM sociometry_choices ch INNER JOIN sociometry_responses r ON r.id=ch.response_id WHERE r.session_id=:id');
            $choiceQuery->execute(['id'=>$childId]);
            $questionMap = ['seat_positive'=>'AG','seat_negative'=>'AH','birthday_positive'=>'AI','birthday_negative'=>'AJ'];
            $counts = [];
            foreach ($choiceQuery->fetchAll(PDO::FETCH_ASSOC) as $choice) {
                $targetId = (int)$choice['chosen_student_id'];
                $questionCode = (string)$choice['question_code'];
                if (!isset($valuesByStudent[$targetId], $questionMap[$questionCode])) continue;
                $column = $questionMap[$questionCode];
                $counts[$targetId][$column] = ($counts[$targetId][$column] ?? 0) + 1;
            }
            if ($hasSociometryResponses) {
                // Входящие выборы показываем каждому ученику класса, даже если
                // он сам не заполнял социометрию и остаётся отмечен жёлтым.
                foreach ($roster as $rosterStudent) {
                    $studentId = (int)$rosterStudent['id'];
                    $values =& $valuesByStudent[$studentId];
                    foreach (['AG','AH','AI','AJ'] as $column) $values[$column] = (int)($counts[$studentId][$column] ?? 0);
                    $values['AK'] = $values['AG'] + $values['AI'];
                    $values['AL'] = $values['AH'] + $values['AJ'];
                    unset($values);
                }
            }
            continue;
        }

        $definition = psyspace_method_definition($pdo, $key);
        if (!$definition) continue;
        $title = mb_strtolower((string)($definition['title'] ?? $link['session_title'] ?? $key), 'UTF-8');
        $responsesQuery = $pdo->prepare('SELECT r.student_id,s.display_name,r.answers_json,r.score FROM method_test_responses r INNER JOIN students s ON s.id=r.student_id WHERE r.session_id=:id ORDER BY s.display_name');
        $responsesQuery->execute(['id'=>$childId]);
        $responses = [];
        foreach ($responsesQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $answers = json_decode((string)$row['answers_json'], true);
            $responseStudentId = (int)$row['student_id'];
            $responses[$responseStudentId] = [
                'answers'=>is_array($answers)?$answers:[],
                'score'=>$row['score'] === null ? null : (float)$row['score'],
            ];
            if (isset($valuesByStudent[$responseStudentId])) $participatedStudents[$responseStudentId] = true;
        }

        if (preg_match('/^raven_spm_([bcde])$/', $key, $match)) {
            $column = ['b'=>'D','c'=>'E','d'=>'F','e'=>'G'][$match[1]];
            foreach ($responses as $studentId => $response) {
                $correctCount = cok_raven_correct_count($response, $definition);
                if ($correctCount !== null) $valuesByStudent[$studentId][$column] = $correctCount;
            }
            continue;
        }

        if ($key === 'intellectual_lability') {
            foreach ($responses as $studentId => $response) {
                $processing = $response['answers']['q1']['processing'] ?? [];
                $grades = is_array($processing) ? ($processing['grades'] ?? []) : [];
                $graded = is_array($grades) ? count(array_filter($grades, static fn($v)=>in_array((string)$v,['correct','wrong','review'],true))) : 0;
                if ($graded > 0) {
                    $score = cok_response_score($response);
                    if ($score !== null) $valuesByStudent[$studentId]['C'] = $score;
                }
            }
            continue;
        }

        if ($key === 'spielberger_andreeva_learning_motivation') {
            foreach ($responses as $studentId => $response) {
                $calculated = cok_andreeva_for_response($response);
                foreach (['J','K','L','M'] as $index => $column) if ($calculated['scores'][$index] !== null) $valuesByStudent[$studentId][$column] = $calculated['scores'][$index];
                if ($calculated['integral'] !== null) $valuesByStudent[$studentId]['N'] = $calculated['integral'];
            }
            continue;
        }

        if ($key === 'spielberger_state_anxiety') {
            foreach ($responses as $studentId => $response) {
                $score = cok_sum_answer_scores($response, $definition);
                if ($score !== null) $valuesByStudent[$studentId]['O'] = $score;
            }
            continue;
        }

        if ($key === 'mipt_khvan_zaitseva') {
            foreach ($responses as $studentId => $response) {
                $calculated = cok_calculate_mipt($response['answers']);
                foreach (['P','Q','R','S'] as $index => $column) $valuesByStudent[$studentId][$column] = $calculated['scores'][$index];
                $valuesByStudent[$studentId]['T'] = $calculated['overall'];
                // Отдельно храним полноту ответов: служебный флаг нельзя записывать в ячейку Excel.
                if (($calculated['answered'] ?? 0) === 30) $miptCompleteStudents[$studentId] = true;
            }
            continue;
        }

        if ($key === 'luscher') {
            foreach ($responses as $studentId => $response) {
                $answers = $response['answers'];
                $ranking = $answers['q1'] ?? [];
                if (is_array($ranking) && count($ranking) === 8) {
                    $codes = [];
                    foreach (array_values($ranking) as $color) {
                        $code = cok_luscher_color_code($color);
                        if ($code === null) {
                            $codes = [];
                            break;
                        }
                        $codes[] = $code;
                    }
                    if (count($codes) === 8 && count(array_unique($codes)) === 8) {
                        $valuesByStudent[$studentId]['U'] = implode(', ', array_slice($codes, 0, 2));
                        $valuesByStudent[$studentId]['V'] = implode(', ', array_slice($codes, 6, 2));
                        $position = [];
                        foreach ($codes as $index => $code) $position[(string)$code] = $index + 1;
                        $vk = cok_luscher_vegetative_coefficient([
                            'red' => $position['3'] ?? null,
                            'yellow' => $position['4'] ?? null,
                            'blue' => $position['1'] ?? null,
                            'green' => $position['2'] ?? null,
                        ]);
                        if ($vk !== null) $valuesByStudent[$studentId]['W'] = $vk;
                    }
                }
                $contextQuestions = ['q3'=>'X','q2'=>'Y','q4'=>'Z','q5'=>'AA','q6'=>'AB','q7'=>'AC'];
                foreach ($contextQuestions as $questionId => $column) {
                    $code = cok_luscher_color_code($answers[$questionId] ?? null);
                    if ($code !== null) $valuesByStudent[$studentId][$column] = $code;
                }
            }
            continue;
        }

        if ($key === 'tree_with_little_people') {
            foreach ($responses as $studentId => $response) {
                $selection = $response['answers']['q1'] ?? [];
                if (is_array($selection)) {
                    $current = cok_scalar($selection['current'] ?? null);
                    $desired = cok_scalar($selection['desired'] ?? null);
                    if ($current !== null) $valuesByStudent[$studentId]['AM'] = $current;
                    if ($desired !== null) $valuesByStudent[$studentId]['AN'] = $desired;
                }
            }
            continue;
        }

        if ($key === 'school_subject_interests') {
            foreach ($responses as $studentId => $response) {
                foreach (['q1'=>'AD','q2'=>'AE','q3'=>'AF'] as $questionId => $column) {
                    $value = cok_scalar($response['answers'][$questionId] ?? null);
                    if ($value !== null) $valuesByStudent[$studentId][$column] = $value;
                }
            }
            continue;
        }

        // These two instruments can be stored as author-created methods in PsySpace.
        // Match their visible title, not the generated custom_* database key.
        if (str_contains($title, 'лусканов') || str_contains($key, 'luskan')) {
            foreach ($responses as $studentId => $response) {
                $score = cok_response_score($response);
                if ($score !== null) $valuesByStudent[$studentId]['I'] = $score;
            }
            continue;
        }

        if (str_contains($title, 'лесен') || str_contains($key, 'ladder')) {
            foreach ($responses as $studentId => $response) {
                foreach (['q1'=>'AO','q2'=>'AP','q3'=>'AQ'] as $questionId => $column) {
                    $value = cok_scalar($response['answers'][$questionId] ?? null);
                    if ($value !== null) $valuesByStudent[$studentId][$column] = $value;
                }
            }
            continue;
        }

        // A separately created CCT method is accepted as well as the color-context
        // questions bundled into the built-in Luscher method.
        if (str_contains($title, 'цто') || str_contains($title, 'цвето-ассоциатив') || str_contains($title, 'цветовой тест отношений') || str_contains($title, 'цветовые отношения')) {
            foreach ($responses as $studentId => $response) {
                foreach (['q1'=>'X','q2'=>'Y','q3'=>'Z','q4'=>'AA','q5'=>'AB','q6'=>'AC'] as $questionId => $column) {
                    $value = cok_scalar($response['answers'][$questionId] ?? null);
                    if ($value !== null) $valuesByStudent[$studentId][$column] = $value;
                }
            }
        }
    }

    foreach ($valuesByStudent as &$values) {
        if (isset($values['D']) || isset($values['E']) || isset($values['F']) || isset($values['G'])) {
            $values['H'] = (float)($values['D'] ?? 0) + (float)($values['E'] ?? 0) + (float)($values['F'] ?? 0) + (float)($values['G'] ?? 0);
        }
    }
    unset($values);

    $templatePath = dirname(__DIR__) . '/cok-template.xlsx.b64';
    if (!is_file($templatePath) || !is_readable($templatePath)) throw new RuntimeException('KOK template file is missing');
    if (!class_exists('ZipArchive') || !class_exists('DOMDocument')) throw new RuntimeException('Excel export requires PHP ZIP and XML extensions');
    $encoded = preg_replace('/\s+/', '', (string)file_get_contents($templatePath));
    $binary = base64_decode($encoded, true);
    if ($binary === false) throw new RuntimeException('KOK template could not be decoded');

    $tempIn = tempnam(sys_get_temp_dir(), 'cok_in_');
    $tempOut = tempnam(sys_get_temp_dir(), 'cok_out_');
    if ($tempIn === false || $tempOut === false) throw new RuntimeException('Temporary file could not be created');
    file_put_contents($tempIn, $binary);

    $inputZip = new ZipArchive();
    if ($inputZip->open($tempIn) !== true) throw new RuntimeException('KOK template is not a valid XLSX file');
    $workbookXml = $inputZip->getFromName('xl/workbook.xml');
    $relsXml = $inputZip->getFromName('xl/_rels/workbook.xml.rels');
    $typesXml = $inputZip->getFromName('[Content_Types].xml');
    $sheetXml = $inputZip->getFromName('xl/worksheets/sheet1.xml');
    $stylesXml = $inputZip->getFromName('xl/styles.xml');
    $sharedStringsXml = $inputZip->getFromName('xl/sharedStrings.xml');
    if ($workbookXml === false || $relsXml === false || $typesXml === false || $sheetXml === false || $stylesXml === false) {
        $inputZip->close();
        throw new RuntimeException('KOK template structure is incomplete');
    }

    $workbookDom = new DOMDocument();
    $workbookDom->preserveWhiteSpace = false;
    if (!$workbookDom->loadXML($workbookXml, LIBXML_NONET)) throw new RuntimeException('Invalid workbook XML');
    $sheetNode = $workbookDom->getElementsByTagNameNS('http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'sheet')->item(0);
    if (!$sheetNode instanceof DOMElement) throw new RuntimeException('Main KOK worksheet not found');
    $keepRelationshipId = $sheetNode->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');

    $updatedSheet = cok_clean_template_sheet($sheetXml, $className, $roster, $valuesByStudent, $participatedStudents);
    $updatedSheet = cok_autofit_worksheet($updatedSheet, is_string($sharedStringsXml) ? $sharedStringsXml : '');
    $updatedStyles = cok_enable_wrap_text($stylesXml);
    [$updatedSheet, $updatedStyles] = cok_style_sociometry_totals($updatedSheet, $updatedStyles);
    [$updatedSheet, $updatedStyles] = cok_style_participation_and_results($updatedSheet, $updatedStyles, $participatedStudents, $roster, $valuesByStudent, $className, $miptCompleteStudents);
    [$updatedSheet, $updatedStyles] = cok_append_interpretation_legend($updatedSheet, $updatedStyles);
    $updatedWorkbook = cok_keep_first_worksheet($workbookXml);
    $updatedWorkbook = cok_force_full_recalculation($updatedWorkbook);
    $updatedRels = cok_keep_first_sheet_relationship($relsXml, $keepRelationshipId);
    $updatedTypes = cok_remove_extra_sheet_content_types($typesXml);

    $outputZip = new ZipArchive();
    if ($outputZip->open($tempOut, ZipArchive::OVERWRITE) !== true) {
        $inputZip->close();
        throw new RuntimeException('Could not create exported XLSX');
    }
    for ($i = 0; $i < $inputZip->numFiles; $i++) {
        $name = $inputZip->getNameIndex($i);
        if ($name === false) continue;
        if ($name === 'xl/calcChain.xml'
            || preg_match('#^xl/worksheets/sheet[2-9][0-9]*\.xml$#', $name)
            || preg_match('#^xl/worksheets/_rels/sheet[2-9][0-9]*\.xml\.rels$#', $name)) continue;
        $contents = $inputZip->getFromIndex($i);
        if ($contents === false) continue;
        if ($name === 'xl/worksheets/sheet1.xml') $contents = $updatedSheet;
        elseif ($name === 'xl/styles.xml') $contents = $updatedStyles;
        elseif ($name === 'xl/workbook.xml') $contents = $updatedWorkbook;
        elseif ($name === 'xl/_rels/workbook.xml.rels') $contents = $updatedRels;
        elseif ($name === '[Content_Types].xml') $contents = $updatedTypes;
        $outputZip->addFromString($name, $contents);
    }
    if (!$outputZip->close()) {
        $inputZip->close();
        throw new RuntimeException('Could not finalize exported XLSX archive');
    }

    $verifyZip = new ZipArchive();
    $verifyResult = $verifyZip->open($tempOut, ZipArchive::CHECKCONS);
    if ($verifyResult !== true) {
        $inputZip->close();
        throw new RuntimeException('Generated XLSX archive failed ZIP consistency check: ' . (string)$verifyResult);
    }
    for ($entryIndex = 0; $entryIndex < $verifyZip->numFiles; $entryIndex++) {
        $entryName = $verifyZip->getNameIndex($entryIndex);
        if (!is_string($entryName) || !preg_match('/\\.xml$/i', $entryName)) continue;
        $entryXml = $verifyZip->getFromIndex($entryIndex);
        if (!is_string($entryXml)) {
            $verifyZip->close();
            $inputZip->close();
            throw new RuntimeException('Could not read XML entry in generated XLSX: ' . $entryName);
        }
        $xmlCheck = new DOMDocument();
        if (!$xmlCheck->loadXML($entryXml, LIBXML_NONET)) {
            $verifyZip->close();
            $inputZip->close();
            throw new RuntimeException('Invalid XML in generated XLSX: ' . $entryName);
        }
    }
    $verifyZip->close();
    $inputZip->close();
    @unlink($tempIn);

    $safeClass = preg_replace('/[^\p{L}\p{N}_-]+/u', '_', $className) ?: 'class';
    $filename = 'Файл_КОК_' . $safeClass . '.xlsx';
    if (function_exists('psyspace_audit')) psyspace_audit($pdo, $user, 'front_test.cok_export', 'front_test_session', (int)$sessionId);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header("Content-Disposition: attachment; filename=\"cok.xlsx\"; filename*=UTF-8''" . rawurlencode($filename));
    header('Content-Length: ' . filesize($tempOut));
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    readfile($tempOut);
    @unlink($tempOut);
    exit;
} catch (Throwable $e) {
    error_log('[PsySpace] KOK Excel export failure: ' . $e->getMessage());
    $payload = ['ok'=>false,'error'=>'export_failed'];
    if (isset($user['role']) && in_array((string)$user['role'], ['admin','psychologist'], true)) {
        $payload['detail'] = mb_substr(preg_replace('/[\r\n\t]+/', ' ', $e->getMessage()), 0, 220, 'UTF-8');
    }
    psyspace_json($payload, 500);
}
