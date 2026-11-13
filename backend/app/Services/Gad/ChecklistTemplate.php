<?php

namespace App\Services\Gad;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Reads and writes the GAD checklist workbook (HGDG "Proj Design" sheet) without external libraries.
 * Ported from the legacy backend/wgad_excel.php.
 */
class ChecklistTemplate
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    public static function defaultPath(): string
    {
        return storage_path('app/templates/GAD-Checklist-Hack4Gov.xlsx');
    }

    /**
     * @return array{
     *     meta: array{sheetName: string, sheetPath: string, scoreCol: int, commentCol: int, totalRow: ?int},
     *     items: list<array{item_code: string, parent_code: ?string, question_text: string, max_score: float, allowed_scores: list<float>, excel_row: int}>
     * }
     */
    public function parse(string $xlsxPath): array
    {
        $zip = $this->open($xlsxPath);
        [$sheetName, $sheetPath] = $this->resolveSheet($zip);
        $sheetXml = $zip->getFromName($sheetPath);
        $shared = $this->sharedStrings($zip);
        $zip->close();

        if ($sheetXml === false) {
            throw new RuntimeException('Worksheet not found in the checklist template.');
        }

        $rows = $this->rows($sheetXml, $shared);

        $scoreCol = 5;
        $commentCol = 6;
        $totalRow = null;
        foreach ($rows as $r => $cells) {
            foreach ($cells as $c => $text) {
                if (preg_match('/Score\s+for\s+the\s+element/i', $text)) {
                    $scoreCol = $c;
                }
                if (preg_match('/Result\s+or\s+comment|Comments?/i', $text)) {
                    $commentCol = $c;
                }
                if ($c === 0 && preg_match('/^TOTAL\s+GAD\s+SCORE/i', $text)) {
                    $totalRow = $r;
                }
            }
        }

        $items = [];
        foreach ($rows as $r => $cells) {
            $rawCode = trim($cells[0] ?? '');
            $question = trim($cells[1] ?? '');

            if (! preg_match('/^\d+(\.\d+)*\.?$/', $rawCode) || $question === '' || preg_match('/^TOTAL\s+GAD\s+SCORE/i', $question)) {
                continue;
            }

            $code = self::normalizeItemCode($rawCode);
            $fallback = is_numeric($cells[$scoreCol] ?? null) ? (float) $cells[$scoreCol] : null;
            $max = self::extractMaxScore($question, $fallback);

            $items[] = [
                'item_code' => $code,
                'parent_code' => str_contains($code, '.') ? strstr($code, '.', true) : null,
                'question_text' => $question,
                'max_score' => $max,
                'allowed_scores' => self::extractAllowedScores($question, $max),
                'excel_row' => $r,
            ];
        }

        if ($items === []) {
            throw new RuntimeException('No checklist items found in the template.');
        }

        return [
            'meta' => [
                'sheetName' => $sheetName,
                'sheetPath' => $sheetPath,
                'scoreCol' => $scoreCol,
                'commentCol' => $commentCol,
                'totalRow' => $totalRow,
            ],
            'items' => $items,
        ];
    }

    /**
     * Copy the template to $outputPath, writing scores and comments into their cells.
     *
     * @param  array<int, array{score: ?float, comment: ?string}>  $cellsByRow  keyed by 1-based Excel row
     */
    public function export(string $templatePath, string $outputPath, array $cellsByRow, float $total): void
    {
        $meta = $this->parse($templatePath)['meta'];

        $zip = $this->open($templatePath);
        $sheetXml = $zip->getFromName($meta['sheetPath']);
        if ($sheetXml === false) {
            $zip->close();
            throw new RuntimeException('Worksheet not found in the checklist template.');
        }

        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = true;
        $dom->loadXML($sheetXml);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('x', self::NS_MAIN);

        foreach ($cellsByRow as $row => $cell) {
            $this->setCell($dom, $xp, $row, $meta['scoreCol'], $cell['score']);
            $this->setCell($dom, $xp, $row, $meta['commentCol'], $cell['comment'] ?? '');
        }

        if ($meta['totalRow'] !== null) {
            $this->setCell($dom, $xp, $meta['totalRow'], $meta['scoreCol'], round($total, 2));
        }

        $out = new ZipArchive;
        if ($out->open($outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $zip->close();
            throw new RuntimeException('Unable to create the graded workbook.');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                continue;
            }
            if (str_ends_with($name, '/')) {
                $out->addEmptyDir($name);

                continue;
            }
            $content = $name === $meta['sheetPath'] ? $dom->saveXML() : $zip->getFromIndex($i);
            $out->addFromString($name, $content === false ? '' : $content);
        }

        $zip->close();
        $out->close();
    }

    /**
     * Excel stores codes like 4.1 as floats (4.0999999999999996); turn them back into "4.1".
     */
    public static function normalizeItemCode(string $raw): string
    {
        $raw = rtrim($raw, '.');
        if (! is_numeric($raw)) {
            return $raw;
        }

        $formatted = number_format(round((float) $raw, 2), 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }

    public static function extractMaxScore(string $question, ?float $fallback): float
    {
        if (preg_match('/max\.?\s*score\s*:\s*([0-9]+(?:\.[0-9]+)?)/i', $question, $m)) {
            return (float) $m[1];
        }
        if (preg_match('/possible\s+scores?\s*[:;]\s*\(?\s*([^\);]+)/i', $question, $m)) {
            preg_match_all('/[0-9]+(?:\.[0-9]+)?/', $m[1], $nums);
            if ($nums[0] !== []) {
                return max(array_map('floatval', $nums[0]));
            }
        }
        if ($fallback !== null && $fallback > 0) {
            return $fallback;
        }

        return 2.0;
    }

    /**
     * Allowed values come from "(possible scores: 0, 0.5, 1.0)" when present, otherwise 0 / half / max.
     *
     * @return list<float>
     */
    public static function extractAllowedScores(string $question, float $max): array
    {
        $values = [];
        if (preg_match('/possible\s+scores?\s*[:;]\s*\(?\s*([^\);]+)/i', $question, $m)) {
            preg_match_all('/[0-9]+(?:\.[0-9]+)?/', $m[1], $nums);
            $values = array_map(fn ($n) => round((float) $n, 2), $nums[0]);
        }

        $values = array_values(array_unique(array_filter($values, fn ($v) => $v <= $max + 0.001)));

        if (count($values) < 2 || ! in_array(round($max, 2), $values, true)) {
            $values = [0.0, floor($max * 50) / 100, round($max, 2)];
        }

        sort($values);

        return array_values(array_unique($values));
    }

    private function open(string $path): ZipArchive
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Unable to open the checklist template.');
        }

        return $zip;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveSheet(ZipArchive $zip): array
    {
        $fallback = ['Sheet1', 'xl/worksheets/sheet1.xml'];
        $workbookXml = $zip->getFromName('xl/workbook.xml');
        if ($workbookXml === false) {
            return $fallback;
        }

        $wb = new DOMDocument;
        $wb->loadXML($workbookXml);
        $xp = new DOMXPath($wb);
        $xp->registerNamespace('x', self::NS_MAIN);

        $target = null;
        foreach ($xp->query('//x:sheets/x:sheet') ?: [] as $sheet) {
            /** @var DOMElement $sheet */
            $target ??= $sheet;
            if (stripos($sheet->getAttribute('name'), 'Proj Design') === 0) {
                $target = $sheet;
                break;
            }
        }
        if (! $target instanceof DOMElement) {
            return $fallback;
        }

        $name = $target->getAttribute('name') ?: 'Sheet1';
        $rid = $target->getAttributeNS(self::NS_REL, 'id');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($relsXml === false || $rid === '') {
            return [$name, $fallback[1]];
        }

        $rels = new DOMDocument;
        $rels->loadXML($relsXml);
        $rx = new DOMXPath($rels);
        $rx->registerNamespace('r', self::NS_PKG_REL);
        $rel = $rx->query("//r:Relationship[@Id='{$rid}']")->item(0);
        if (! $rel instanceof DOMElement) {
            return [$name, $fallback[1]];
        }

        $targetPath = ltrim($rel->getAttribute('Target'), '/');

        return [$name, str_starts_with($targetPath, 'xl/') ? $targetPath : 'xl/'.$targetPath];
    }

    /**
     * @return list<string>
     */
    private function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }

        $dom = new DOMDocument;
        $dom->loadXML($xml);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('x', self::NS_MAIN);

        $strings = [];
        foreach ($xp->query('//x:si') ?: [] as $si) {
            $parts = [];
            foreach ($xp->query('.//x:t', $si) ?: [] as $t) {
                $parts[] = $t->textContent;
            }
            $strings[] = implode('', $parts);
        }

        return $strings;
    }

    /**
     * @param  list<string>  $shared
     * @return array<int, array<int, string>> row number => [column index => text]
     */
    private function rows(string $sheetXml, array $shared): array
    {
        $dom = new DOMDocument;
        $dom->loadXML($sheetXml);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('x', self::NS_MAIN);

        $rows = [];
        foreach ($xp->query('//x:worksheet/x:sheetData/x:row') ?: [] as $rowNode) {
            /** @var DOMElement $rowNode */
            $rowNum = (int) $rowNode->getAttribute('r');
            if ($rowNum <= 0) {
                continue;
            }

            $cells = [];
            foreach ($xp->query('x:c', $rowNode) ?: [] as $cell) {
                /** @var DOMElement $cell */
                if (! preg_match('/^([A-Z]+)\d+$/', $cell->getAttribute('r'), $m)) {
                    continue;
                }
                $type = $cell->getAttribute('t');
                if ($type === 's') {
                    $v = $xp->query('x:v', $cell)->item(0);
                    $value = $v ? ($shared[(int) $v->textContent] ?? '') : '';
                } elseif ($type === 'inlineStr') {
                    $value = '';
                    foreach ($xp->query('x:is/x:t', $cell) ?: [] as $t) {
                        $value .= $t->textContent;
                    }
                } else {
                    $v = $xp->query('x:v', $cell)->item(0);
                    $value = $v ? $v->textContent : '';
                }
                $cells[self::columnIndex($m[1])] = trim($value);
            }

            if ($cells !== []) {
                $rows[$rowNum] = $cells;
            }
        }
        ksort($rows);

        return $rows;
    }

    private function setCell(DOMDocument $dom, DOMXPath $xp, int $rowNum, int $colIndex, float|string|null $value): void
    {
        $sheetData = $xp->query('//x:worksheet/x:sheetData')->item(0);
        if (! $sheetData instanceof DOMElement) {
            throw new RuntimeException('Invalid worksheet: missing sheetData.');
        }

        $row = $xp->query("x:row[@r='{$rowNum}']", $sheetData)->item(0);
        if (! $row instanceof DOMElement) {
            $row = $dom->createElementNS(self::NS_MAIN, 'row');
            $row->setAttribute('r', (string) $rowNum);
            $sheetData->appendChild($row);
        }

        $ref = self::columnLetters($colIndex).$rowNum;
        $cell = $xp->query("x:c[@r='{$ref}']", $row)->item(0);
        if (! $cell instanceof DOMElement) {
            $cell = $dom->createElementNS(self::NS_MAIN, 'c');
            $cell->setAttribute('r', $ref);
            $row->appendChild($cell);
        }
        while ($cell->firstChild) {
            $cell->removeChild($cell->firstChild);
        }

        if (is_float($value) || is_int($value)) {
            $cell->removeAttribute('t');
            $cell->appendChild($dom->createElementNS(self::NS_MAIN, 'v', (string) $value));

            return;
        }

        $cell->setAttribute('t', 'inlineStr');
        $is = $dom->createElementNS(self::NS_MAIN, 'is');
        $t = $dom->createElementNS(self::NS_MAIN, 't');
        $t->appendChild($dom->createTextNode((string) $value));
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $is->appendChild($t);
        $cell->appendChild($is);
    }

    private static function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $index = $index * 26 + (ord($ch) - 64);
        }

        return $index - 1;
    }

    private static function columnLetters(int $index): string
    {
        $index++;
        $letters = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letters = chr(65 + $mod).$letters;
            $index = intdiv($index - 1, 26);
        }

        return $letters;
    }
}
