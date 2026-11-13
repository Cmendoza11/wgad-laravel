<?php

namespace App\Services\Gad;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Splits a .docx proposal into numbered sections (title + text lines) without external libraries.
 * Headings are detected from Word heading styles / outline levels, with a fallback for short bold or
 * ALL-CAPS paragraphs. Table rows become one line each ("cell | cell | cell").
 */
class DocxSections
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const MAX_HEADING_LENGTH = 120;

    /**
     * Largest uncompressed document body we parse. Real proposals are a few MB at most; this stops zip bombs.
     */
    public const MAX_DOCUMENT_XML_BYTES = 30 * 1024 * 1024;

    /**
     * @return list<array{number: int, title: string, lines: list<string>, line_count: int}>
     */
    public function parse(string $docxPath): array
    {
        $zip = new ZipArchive;
        if ($zip->open($docxPath) !== true) {
            throw new RuntimeException('The file is not a valid .docx document.');
        }
        $stat = $zip->statName('word/document.xml');
        if ($stat !== false && $stat['size'] > self::MAX_DOCUMENT_XML_BYTES) {
            $zip->close();
            throw new RuntimeException('The .docx document is too large to read.');
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if ($xml === false) {
            throw new RuntimeException('The .docx file has no document body.');
        }

        $dom = new DOMDocument;
        $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', self::NS_W);

        $body = $xp->query('/w:document/w:body')->item(0);
        if (! $body instanceof DOMElement) {
            return [];
        }

        $sections = [];
        $current = ['title' => 'Preamble', 'lines' => []];

        foreach ($this->blocks($body) as $block) {
            if ($block->localName === 'tbl') {
                foreach ($xp->query('w:tr', $block) as $row) {
                    $cells = [];
                    foreach ($xp->query('w:tc', $row) as $cell) {
                        $text = $this->collapse($this->text($xp, $cell));
                        if ($text !== '') {
                            $cells[] = $text;
                        }
                    }
                    if ($cells) {
                        $current['lines'][] = implode(' | ', $cells);
                    }
                }

                continue;
            }

            $text = $this->collapse($this->text($xp, $block));
            if ($text === '') {
                continue;
            }

            if ($this->isHeading($xp, $block, $text)) {
                if ($current['lines'] || $current['title'] !== 'Preamble') {
                    $sections[] = $current;
                }
                $current = ['title' => $text, 'lines' => []];
            } else {
                $current['lines'][] = $text;
            }
        }

        if ($current['lines'] || $current['title'] !== 'Preamble') {
            $sections[] = $current;
        }

        return array_map(fn (array $s, int $i) => [
            'number' => $i + 1,
            'title' => $s['title'],
            'lines' => $s['lines'],
            'line_count' => count($s['lines']),
        ], $sections, array_keys($sections));
    }

    /**
     * Plain-text rendering used as the AI's view of the document: "[Section n] Title" followed by its lines.
     *
     * @param  list<array{number: int, title: string, lines: list<string>}>  $sections
     */
    public static function toText(array $sections): string
    {
        return implode("\n\n", array_map(
            fn ($s) => "[Section {$s['number']}] {$s['title']}".($s['lines'] ? "\n".implode("\n", $s['lines']) : ''),
            $sections,
        ));
    }

    /**
     * Top-level paragraphs and tables in document order; content controls (w:sdt) are unwrapped.
     *
     * @return list<DOMElement>
     */
    private function blocks(DOMElement $parent): array
    {
        $blocks = [];
        foreach ($parent->childNodes as $node) {
            if (! $node instanceof DOMElement || $node->namespaceURI !== self::NS_W) {
                continue;
            }
            if ($node->localName === 'p' || $node->localName === 'tbl') {
                $blocks[] = $node;
            } elseif ($node->localName === 'sdt') {
                foreach ($node->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->localName === 'sdtContent') {
                        array_push($blocks, ...$this->blocks($child));
                    }
                }
            }
        }

        return $blocks;
    }

    private function text(DOMXPath $xp, DOMElement $node): string
    {
        $out = '';
        // Tabs, line breaks and the paragraph boundaries inside table cells all become spaces.
        foreach ($xp->query('.//w:t | .//w:tab | .//w:br | .//w:p', $node) as $part) {
            $out .= $part->localName === 't' ? $part->textContent : ' ';
        }

        return $out;
    }

    private function collapse(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    private function isHeading(DOMXPath $xp, DOMElement $p, string $text): bool
    {
        if (mb_strlen($text) > self::MAX_HEADING_LENGTH) {
            return false;
        }

        $style = $xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $p);
        if (preg_match('/^(heading\s*\d|title|subtitle)/i', str_replace('-', '', (string) $style))) {
            return true;
        }
        if ($xp->query('w:pPr/w:outlineLvl', $p)->length > 0) {
            return true;
        }

        // Fallback for documents formatted by hand: short paragraphs that are fully bold or ALL CAPS.
        if (preg_match('/[.;,]$/u', $text) || mb_strlen($text) < 3) {
            return false;
        }
        $letters = preg_replace('/[^\p{L}]/u', '', $text) ?? '';
        if (mb_strlen($letters) >= 4 && mb_strtoupper($letters) === $letters) {
            return true;
        }

        $runs = $xp->query('w:r[w:t]', $p);
        if ($runs->length === 0) {
            return false;
        }
        foreach ($runs as $run) {
            $bold = $xp->query('w:rPr/w:b[not(@w:val="0") and not(@w:val="false")]', $run)->length > 0;
            if (! $bold && trim($run->textContent) !== '') {
                return false;
            }
        }

        return true;
    }
}
