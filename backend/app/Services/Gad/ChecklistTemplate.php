<?php

namespace App\Services\Gad;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Reads and fills the GAD Score Form workbook (HGDG "Proj Design" sheet) without external libraries.
 * Ported from the legacy backend/wgad_excel.php.
 */
class ChecklistTemplate
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /**
     * Cell styles already copied with text wrapping during the current export, original index => copy index.
     *
     * @var array<int, int>
     */
    private array $wrappedStyles = [];

    /**
     * The GAD Score Form ("Proj Design" sheet of the HGDG checklist) used by the GAD office.
     */
    public static function defaultPath(): string
    {
        return resource_path('templates/GAD-Score-Form.xlsx');
    }

    /**
     * @return array{
     *     meta: array{
     *         sheetName: string,
     *         sheetPath: string,
     *         scoreCol: int,
     *         commentCol: int,
     *         totalRow: ?int,
     *         responseCols: array{no: ?int, partly: ?int, yes: ?int},
     *         headerCells: array<string, array{row: int, col: int, label: string}>,
     *         bands: list<array{min: float, text: string}>
     *     },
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
        $responseCols = ['no' => null, 'partly' => null, 'yes' => null];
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
                if (preg_match('/^No\b/i', $text)) {
                    $responseCols['no'] ??= $c;
                } elseif (preg_match('/^Partly\s+yes/i', $text)) {
                    $responseCols['partly'] ??= $c;
                } elseif (preg_match('/^Yes\b/i', $text)) {
                    $responseCols['yes'] ??= $c;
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
                'responseCols' => $responseCols,
                'headerCells' => $this->headerCells($rows, $items[0]['excel_row']),
                'bands' => $this->interpretationBands($rows, $totalRow),
            ],
            'items' => $items,
        ];
    }

    /**
     * Copy the template to $outputPath and fill it in the way the GAD office fills the form by hand:
     *  - header: program/project title, office, proponent(s) and their position(s);
     *  - col. 2: each score in its response column (No / Partly yes / Yes); an element with sub-items shows
     *    the sum of its sub-items per column;
     *  - col. 3: the score of every element (sub-items stay empty so the template's SUM total stays right);
     *  - col. 4: the comments, one block per merged comment cell, and the interpretation beside the total.
     *
     * @param  array<int, array{code: string, score: ?float, max: float, comment: ?string, parent_row: ?int}>  $rows  keyed by 1-based Excel row
     * @param  array{program_title?: ?string, project_title?: ?string, office?: ?string, proponents?: ?string, positions?: ?string}  $details
     */
    public function export(string $templatePath, string $outputPath, array $rows, float $total, array $details = []): void
    {
        $meta = $this->parse($templatePath)['meta'];

        $zip = $this->open($templatePath);
        $sheetXml = $zip->getFromName($meta['sheetPath']);
        $stylesXml = $zip->getFromName('xl/styles.xml');
        if ($sheetXml === false) {
            $zip->close();
            throw new RuntimeException('Worksheet not found in the checklist template.');
        }

        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = true;
        $dom->loadXML($sheetXml);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('x', self::NS_MAIN);

        $styles = null;
        if ($stylesXml !== false) {
            $styles = new DOMDocument;
            $styles->preserveWhiteSpace = true;
            $styles->loadXML($stylesXml);
        }

        $layout = $this->layout($xp);
        $this->wrappedStyles = [];

        $this->fillHeader($dom, $xp, $styles, $layout, $meta['headerCells'], $details);
        $this->fillScores($dom, $xp, $meta, $rows);
        $this->fillComments($dom, $xp, $layout, $meta['commentCol'], $rows);

        if ($meta['totalRow'] !== null) {
            $this->setCell($dom, $xp, $meta['totalRow'], $meta['scoreCol'], round($total, 2), keepFormula: true);

            $result = $this->interpretation($meta['bands'], $total);
            if ($result !== null) {
                $this->setCell($dom, $xp, $meta['totalRow'], $meta['commentCol'], $result);
                $this->fitRowHeight($xp, $layout, $meta['totalRow'], $meta['commentCol'], $result);
            }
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
            $content = match (true) {
                $name === $meta['sheetPath'] => $dom->saveXML(),
                $name === 'xl/styles.xml' && $styles !== null => $styles->saveXML(),
                default => $zip->getFromIndex($i),
            };
            $out->addFromString($name, $content === false ? '' : $content);
        }

        $zip->close();
        $out->close();
    }

    /**
     * The interpretation line of the band the total falls in, e.g. "Proposed project is gender-sensitive (Project passes the GAD test)."
     *
     * @param  list<array{min: float, text: string}>  $bands
     */
    public function interpretation(array $bands, float $total): ?string
    {
        $match = null;
        foreach ($bands as $band) {
            if ($total + 0.0001 >= $band['min'] && ($match === null || $band['min'] >= $match['min'])) {
                $match = $band;
            }
        }

        return $match['text'] ?? null;
    }

    /**
     * @param  array<string, array{row: int, col: int, label: string}>  $headerCells
     * @param  array{program_title?: ?string, project_title?: ?string, office?: ?string, proponents?: ?string, positions?: ?string}  $details
     * @param  array{widths: array<int, float>, defaultWidth: float, defaultHeight: float, merges: list<array{0: int, 1: int, 2: int, 3: int}>}  $layout
     */
    private function fillHeader(DOMDocument $dom, DOMXPath $xp, ?DOMDocument $styles, array $layout, array $headerCells, array $details): void
    {
        foreach ($headerCells as $key => $cell) {
            if (! array_key_exists($key, $details)) {
                continue;
            }

            $value = trim((string) $details[$key]);
            $text = $value === '' ? $cell['label'] : $cell['label'].' '.$value;

            $node = $this->setCell($dom, $xp, $cell['row'], $cell['col'], $text);
            if ($styles !== null && $node->hasAttribute('s')) {
                $node->setAttribute('s', (string) $this->wrappingStyle($styles, (int) $node->getAttribute('s')));
            }
            $this->fitRowHeight($xp, $layout, $cell['row'], $cell['col'], $text);
        }
    }

    /**
     * @param  array{scoreCol: int, responseCols: array{no: ?int, partly: ?int, yes: ?int}}  $meta
     * @param  array<int, array{code: string, score: ?float, max: float, comment: ?string, parent_row: ?int}>  $rows
     */
    private function fillScores(DOMDocument $dom, DOMXPath $xp, array $meta, array $rows): void
    {
        $columnSums = [];
        foreach ($rows as $row => $item) {
            if ($item['parent_row'] === null || $item['score'] === null) {
                continue;
            }
            $col = $this->responseColumn($meta['responseCols'], $item['score'], $item['max']);
            if ($col !== null) {
                $this->setCell($dom, $xp, $row, $col, round($item['score'], 2), keepFormula: true);
                $columnSums[$item['parent_row']][$col] = ($columnSums[$item['parent_row']][$col] ?? 0) + $item['score'];
            }
        }

        foreach ($rows as $row => $item) {
            if ($item['parent_row'] !== null || $item['score'] === null) {
                continue;
            }

            if (isset($columnSums[$row])) {
                foreach ($columnSums[$row] as $col => $sum) {
                    $this->setCell($dom, $xp, $row, $col, round(min($sum, $item['max']), 2), keepFormula: true);
                }
            } else {
                $col = $this->responseColumn($meta['responseCols'], $item['score'], $item['max']);
                if ($col !== null) {
                    $this->setCell($dom, $xp, $row, $col, round($item['score'], 2), keepFormula: true);
                }
            }

            $this->setCell($dom, $xp, $row, $meta['scoreCol'], round($item['score'], 2), keepFormula: true);
        }
    }

    /**
     * Comments share a merged cell per group of items (e.g. G15:G24 covers items 4 to 8), so the comments of a
     * group are written together into the group's top cell, labelled by item when there is more than one.
     *
     * @param  array{widths: array<int, float>, defaultWidth: float, defaultHeight: float, merges: list<array{0: int, 1: int, 2: int, 3: int}>}  $layout
     * @param  array<int, array{code: string, score: ?float, max: float, comment: ?string, parent_row: ?int}>  $rows
     */
    private function fillComments(DOMDocument $dom, DOMXPath $xp, array $layout, int $commentCol, array $rows): void
    {
        $groups = [];
        foreach ($rows as $row => $item) {
            $comment = trim((string) $item['comment']);
            if ($comment === '') {
                continue;
            }
            $range = $this->mergedRange($layout['merges'], $row, $commentCol);
            $anchor = $range === null ? $row : $range[1];
            $groups[$anchor][] = ['code' => $item['code'], 'comment' => $comment];
        }

        foreach ($groups as $anchor => $comments) {
            $text = count($comments) === 1
                ? $comments[0]['comment']
                : implode("\n", array_map(fn ($c) => $c['code'].' – '.$c['comment'], $comments));

            $this->setCell($dom, $xp, $anchor, $commentCol, $text);
            $this->fitRowHeight($xp, $layout, $anchor, $commentCol, $text);
        }
    }

    /**
     * @param  array{no: ?int, partly: ?int, yes: ?int}  $responseCols
     */
    private function responseColumn(array $responseCols, float $score, float $max): ?int
    {
        return match (true) {
            $score <= 0.0001 => $responseCols['no'],
            $score >= $max - 0.0001 => $responseCols['yes'],
            default => $responseCols['partly'],
        };
    }

    /**
     * Header labels such as "PROJECT TITLE:" above the checklist, keyed by the detail that fills them.
     *
     * @param  array<int, array<int, string>>  $rows
     * @return array<string, array{row: int, col: int, label: string}>
     */
    private function headerCells(array $rows, int $firstItemRow): array
    {
        $patterns = [
            'program_title' => '/^PROGRAM\s+TITLE/i',
            'project_title' => '/^PROJECT\s+TITLE/i',
            'office' => '/^DEPARTMENT|^COLLEGE|^OFFICE/i',
            'proponents' => '/^PROPONENT/i',
            'positions' => '/^POSITION|^DESIGNATION/i',
        ];

        $cells = [];
        foreach ($rows as $r => $columns) {
            if ($r >= $firstItemRow) {
                break;
            }
            foreach ($columns as $c => $text) {
                foreach ($patterns as $key => $pattern) {
                    if (! isset($cells[$key]) && preg_match($pattern, $text)) {
                        $colon = strpos($text, ':');
                        $label = $colon === false ? rtrim($text).':' : substr($text, 0, $colon + 1);
                        $cells[$key] = ['row' => $r, 'col' => $c, 'label' => trim($label)];
                    }
                }
            }
        }

        return $cells;
    }

    /**
     * The "Interpretation of the GAD score" table under the total: "8.0-14.9 | Proposed project is gender-sensitive ...".
     *
     * @param  array<int, array<int, string>>  $rows
     * @return list<array{min: float, text: string}>
     */
    private function interpretationBands(array $rows, ?int $totalRow): array
    {
        $bands = [];
        foreach ($rows as $r => $cells) {
            if ($totalRow === null || $r <= $totalRow) {
                continue;
            }
            $range = $cells[0] ?? '';
            $text = trim($cells[1] ?? '');
            if ($text !== '' && preg_match('/^\s*(\d+(?:\.\d+)?)\s*\D{1,3}\s*\d+(?:\.\d+)?\s*$/u', $range, $m)) {
                $bands[] = ['min' => (float) $m[1], 'text' => $text];
            }
        }

        return $bands;
    }

    /**
     * Column widths, row height default and merged ranges, used to grow rows so that filled-in text prints in full.
     *
     * @return array{widths: array<int, float>, defaultWidth: float, defaultHeight: float, merges: list<array{0: int, 1: int, 2: int, 3: int}>}
     */
    private function layout(DOMXPath $xp): array
    {
        $format = $xp->query('//x:worksheet/x:sheetFormatPr')->item(0);
        $defaultWidth = $format instanceof DOMElement && $format->hasAttribute('defaultColWidth') ? (float) $format->getAttribute('defaultColWidth') : 8.43;
        $defaultHeight = $format instanceof DOMElement && $format->hasAttribute('defaultRowHeight') ? (float) $format->getAttribute('defaultRowHeight') : 15.0;

        $widths = [];
        foreach ($xp->query('//x:worksheet/x:cols/x:col') ?: [] as $col) {
            /** @var DOMElement $col */
            for ($i = (int) $col->getAttribute('min'); $i <= (int) $col->getAttribute('max'); $i++) {
                $widths[$i - 1] = (float) $col->getAttribute('width');
            }
        }

        $merges = [];
        foreach ($xp->query('//x:worksheet/x:mergeCells/x:mergeCell') ?: [] as $merge) {
            /** @var DOMElement $merge */
            if (preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/', $merge->getAttribute('ref'), $m)) {
                $merges[] = [self::columnIndex($m[1]), (int) $m[2], self::columnIndex($m[3]), (int) $m[4]];
            }
        }

        return ['widths' => $widths, 'defaultWidth' => $defaultWidth, 'defaultHeight' => $defaultHeight, 'merges' => $merges];
    }

    /**
     * @param  list<array{0: int, 1: int, 2: int, 3: int}>  $merges
     * @return array{0: int, 1: int, 2: int, 3: int}|null [firstCol, firstRow, lastCol, lastRow]
     */
    private function mergedRange(array $merges, int $row, int $col): ?array
    {
        foreach ($merges as $range) {
            if ($col >= $range[0] && $col <= $range[2] && $row >= $range[1] && $row <= $range[3]) {
                return $range;
            }
        }

        return null;
    }

    /**
     * Excel does not grow rows for wrapped text it did not lay out itself, so estimate the lines the text needs
     * (10 pt Arial) and make the cell's rows tall enough for it.
     *
     * @param  array{widths: array<int, float>, defaultWidth: float, defaultHeight: float, merges: list<array{0: int, 1: int, 2: int, 3: int}>}  $layout
     */
    private function fitRowHeight(DOMXPath $xp, array $layout, int $row, int $col, string $text): void
    {
        [$firstCol, $firstRow, $lastCol, $lastRow] = $this->mergedRange($layout['merges'], $row, $col) ?? [$col, $row, $col, $row];

        $width = 0.0;
        for ($c = $firstCol; $c <= $lastCol; $c++) {
            $width += $layout['widths'][$c] ?? $layout['defaultWidth'];
        }
        $charsPerLine = max(1, (int) floor($width * 1.05));

        $lines = 0;
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $lines += max(1, (int) ceil(mb_strlen($paragraph) * 1.1 / $charsPerLine));
        }
        $needed = $lines * 12.75 + 4;

        $rowNodes = [];
        $current = 0.0;
        for ($r = $firstRow; $r <= $lastRow; $r++) {
            $node = $xp->query("//x:worksheet/x:sheetData/x:row[@r='{$r}']")->item(0);
            $rowNodes[$r] = $node instanceof DOMElement ? $node : null;
            $current += $node instanceof DOMElement && $node->hasAttribute('ht') ? (float) $node->getAttribute('ht') : $layout['defaultHeight'];
        }

        $last = $rowNodes[$lastRow];
        if ($needed <= $current || $last === null) {
            return;
        }

        $lastHeight = $last->hasAttribute('ht') ? (float) $last->getAttribute('ht') : $layout['defaultHeight'];
        $last->setAttribute('ht', (string) round($lastHeight + $needed - $current, 2));
        $last->setAttribute('customHeight', '1');
    }

    /**
     * Index of a copy of cell style $index that wraps text (the style itself when it already does).
     */
    private function wrappingStyle(DOMDocument $styles, int $index): int
    {
        if (isset($this->wrappedStyles[$index])) {
            return $this->wrappedStyles[$index];
        }

        return $this->wrappedStyles[$index] = $this->copyStyleWithWrap($styles, $index);
    }

    private function copyStyleWithWrap(DOMDocument $styles, int $index): int
    {
        $xp = new DOMXPath($styles);
        $xp->registerNamespace('x', self::NS_MAIN);
        $cellXfs = $xp->query('//x:styleSheet/x:cellXfs')->item(0);
        $xf = $xp->query('//x:styleSheet/x:cellXfs/x:xf')->item($index);
        if (! $cellXfs instanceof DOMElement || ! $xf instanceof DOMElement) {
            return $index;
        }

        $alignment = $xp->query('x:alignment', $xf)->item(0);
        if ($alignment instanceof DOMElement && $alignment->getAttribute('wrapText') === '1') {
            return $index;
        }

        $copy = $xf->cloneNode(true);
        assert($copy instanceof DOMElement);
        $copyAlignment = $xp->query('x:alignment', $copy)->item(0);
        if (! $copyAlignment instanceof DOMElement) {
            $copyAlignment = $styles->createElementNS(self::NS_MAIN, 'alignment');
            $copy->insertBefore($copyAlignment, $copy->firstChild);
        }
        $copyAlignment->setAttribute('wrapText', '1');
        $copy->setAttribute('applyAlignment', '1');
        $cellXfs->appendChild($copy);

        $count = $xp->query('x:xf', $cellXfs)->length;
        $cellXfs->setAttribute('count', (string) $count);

        return $count - 1;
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

    /**
     * Write a value into a cell, keeping its style. Rows and cells that are missing are inserted in sheet order.
     * With $keepFormula a formula cell keeps its formula and only gets $value as its cached result.
     */
    private function setCell(DOMDocument $dom, DOMXPath $xp, int $rowNum, int $colIndex, float|string|null $value, bool $keepFormula = false): DOMElement
    {
        $sheetData = $xp->query('//x:worksheet/x:sheetData')->item(0);
        if (! $sheetData instanceof DOMElement) {
            throw new RuntimeException('Invalid worksheet: missing sheetData.');
        }

        $row = $xp->query("x:row[@r='{$rowNum}']", $sheetData)->item(0);
        if (! $row instanceof DOMElement) {
            $row = $dom->createElementNS(self::NS_MAIN, 'row');
            $row->setAttribute('r', (string) $rowNum);
            $next = null;
            foreach ($xp->query('x:row', $sheetData) ?: [] as $existing) {
                /** @var DOMElement $existing */
                if ((int) $existing->getAttribute('r') > $rowNum) {
                    $next = $existing;
                    break;
                }
            }
            $sheetData->insertBefore($row, $next);
        }

        $ref = self::columnLetters($colIndex).$rowNum;
        $cell = $xp->query("x:c[@r='{$ref}']", $row)->item(0);
        if (! $cell instanceof DOMElement) {
            $cell = $dom->createElementNS(self::NS_MAIN, 'c');
            $cell->setAttribute('r', $ref);
            $previous = null;
            $next = null;
            foreach ($xp->query('x:c', $row) ?: [] as $existing) {
                /** @var DOMElement $existing */
                if (preg_match('/^([A-Z]+)/', $existing->getAttribute('r'), $m) && self::columnIndex($m[1]) > $colIndex) {
                    $next = $existing;
                    break;
                }
                $previous = $existing;
            }
            // A cell missing from the template takes the look (borders, alignment) of its left neighbour.
            if ($previous !== null && $previous->hasAttribute('s')) {
                $cell->setAttribute('s', $previous->getAttribute('s'));
            }
            $row->insertBefore($cell, $next);
        }

        $formula = $keepFormula ? $xp->query('x:f', $cell)->item(0) : null;
        while ($cell->firstChild) {
            $cell->removeChild($cell->firstChild);
        }

        if (is_float($value) || is_int($value)) {
            $cell->removeAttribute('t');
            if ($formula !== null) {
                $cell->appendChild($formula);
            }
            $cell->appendChild($dom->createElementNS(self::NS_MAIN, 'v', (string) $value));

            return $cell;
        }

        $cell->setAttribute('t', 'inlineStr');
        $is = $dom->createElementNS(self::NS_MAIN, 'is');
        $t = $dom->createElementNS(self::NS_MAIN, 't');
        $t->appendChild($dom->createTextNode((string) $value));
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $is->appendChild($t);
        $cell->appendChild($is);

        return $cell;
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
