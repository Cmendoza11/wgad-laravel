<?php

namespace App\Services\Gad;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Reads the details the GAD Score Form needs from a proposal .docx, and writes the GAD evaluator's comment into
 * the proposal's "Reviewed and Checked by" block:
 *
 *     JAMAEL G. BANTOG
 *     Deputy Director for Gender and Development (GAD) - Bongabong Campus
 *     Comment: Proposed project is gender-sensitive with 13.5 GAD Score (Project passes the GAD test).
 */
class ProposalDocument
{
    private const NS_W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * How many paragraphs above a "Comment:" line may hold the GAD reviewer's name and designation.
     */
    private const SIGNATORY_LOOKBACK = 4;

    /**
     * Elements of a run's properties that must come after <w:u> (OOXML schema order).
     */
    private const AFTER_UNDERLINE = ['effect', 'bdr', 'shd', 'fitText', 'vertAlign', 'rtl', 'cs', 'em', 'lang', 'eastAsianLayout', 'specVanish', 'oMath'];

    /**
     * @return array{program_title: ?string, proponents: ?string, positions: ?string}
     */
    public function details(string $docxPath): array
    {
        $paragraphs = array_values(array_filter(
            array_map(fn (DOMElement $p) => $this->text($p), $this->paragraphs($this->load($docxPath))),
            fn (string $text) => $text !== '',
        ));

        $programTitle = null;
        foreach ($paragraphs as $text) {
            if (preg_match('/^PROGRAM\s+TITLE[^:]*:\s*(.+)$/i', $text, $m)) {
                $programTitle = trim($m[1]);
                break;
            }
        }

        $people = $this->people($paragraphs, '/^CONTACT\s+PERSONS?\s*:\s*(.*)$/i')
            ?: $this->people($paragraphs, '/^Prepared\s+by\s*:\s*(.*)$/i');

        $positions = implode(' / ', array_filter(array_column($people, 'position')));

        return [
            'program_title' => $programTitle,
            'proponents' => $people === [] ? null : implode(' / ', array_column($people, 'name')),
            'positions' => $positions === '' ? null : $positions,
        ];
    }

    /**
     * Copy $sourcePath to $destinationPath with $comment written after the "Comment:" label of the GAD reviewer.
     * Returns false (and writes nothing) when the document has no such line.
     */
    public function writeGadComment(string $sourcePath, string $destinationPath, string $comment): bool
    {
        $dom = $this->load($sourcePath);
        $paragraph = $this->gadCommentParagraph($this->paragraphs($dom));
        if ($paragraph === null) {
            return false;
        }

        $this->fillComment($dom, $paragraph, $comment);

        if (! copy($sourcePath, $destinationPath)) {
            throw new RuntimeException('Unable to create the reviewed proposal document.');
        }

        $zip = new ZipArchive;
        if ($zip->open($destinationPath) !== true) {
            throw new RuntimeException('Unable to create the reviewed proposal document.');
        }
        $zip->addFromString('word/document.xml', (string) $dom->saveXML());
        $zip->close();

        return true;
    }

    /**
     * Names and positions listed under a label, e.g.
     * "CONTACT PERSON: MS. HANNAH JOY Y. PAZ" / "President, ITS" / "MR. CHRISTIAN I. CABRERA, MSIT" / "Adviser, ITS".
     * Names are written in capitals; the line after a name is its position.
     *
     * @param  list<string>  $paragraphs
     * @return list<array{name: string, position: ?string}>
     */
    private function people(array $paragraphs, string $labelPattern): array
    {
        foreach ($paragraphs as $index => $text) {
            if (! preg_match($labelPattern, $text, $m)) {
                continue;
            }

            $lines = trim($m[1]) === '' ? [] : [trim($m[1])];
            for ($i = $index + 1; $i < count($paragraphs) && count($lines) < 8; $i++) {
                $line = $paragraphs[$i];
                if (str_contains($line, ':')) {
                    break;
                }
                $lines[] = $line;
            }

            $people = [];
            foreach ($lines as $line) {
                if ($this->isName($line)) {
                    $people[] = ['name' => $line, 'position' => null];
                } elseif ($people !== [] && end($people)['position'] === null) {
                    $people[array_key_last($people)]['position'] = $line;
                } else {
                    break;
                }
            }

            return $people;
        }

        return [];
    }

    private function isName(string $line): bool
    {
        return preg_match('/\p{Lu}{2,}/u', $line) === 1 && mb_strtoupper($line) === $line
            || preg_match('/^(?:MS|MR|MRS|DR|ENGR|PROF)\.\s/u', $line) === 1;
    }

    /**
     * The first "Comment:" line whose signatory (the few lines above it) is the Gender and Development reviewer.
     *
     * @param  list<DOMElement>  $paragraphs
     */
    private function gadCommentParagraph(array $paragraphs): ?DOMElement
    {
        foreach ($paragraphs as $index => $paragraph) {
            if (! preg_match('/^Comments?\s*:/i', $this->text($paragraph))) {
                continue;
            }

            $seen = 0;
            for ($i = $index - 1; $i >= 0 && $seen < self::SIGNATORY_LOOKBACK; $i--) {
                $text = $this->text($paragraphs[$i]);
                if ($text === '') {
                    continue;
                }
                if (preg_match('/^Comments?\s*:/i', $text)) {
                    break;
                }
                if (preg_match('/Gender\s+and\s+Development|\bGAD\b/i', $text)) {
                    return $paragraph;
                }
                $seen++;
            }
        }

        return null;
    }

    /**
     * Rebuild the paragraph as "Comment:" followed by the underlined comment, in the paragraph's own font.
     * Any earlier comment on that line (e.g. from a previous evaluation) is replaced.
     */
    private function fillComment(DOMDocument $dom, DOMElement $paragraph, string $comment): void
    {
        $xp = $this->xpath($dom);
        preg_match('/^(Comments?\s*:)/i', $this->text($paragraph), $m);
        $label = $m[1];

        $baseProps = null;
        foreach ($xp->query('.//w:r[w:t]', $paragraph) ?: [] as $run) {
            $props = $xp->query('w:rPr', $run)->item(0);
            $baseProps = $props instanceof DOMElement ? $props : null;
            break;
        }

        foreach (iterator_to_array($paragraph->childNodes) as $child) {
            if (! ($child instanceof DOMElement && $child->localName === 'pPr')) {
                $paragraph->removeChild($child);
            }
        }

        $paragraph->appendChild($this->run($dom, $baseProps, $label, underline: false));
        $paragraph->appendChild($this->run($dom, $baseProps, ' '.$comment, underline: true));
    }

    private function run(DOMDocument $dom, ?DOMElement $baseProps, string $text, bool $underline): DOMElement
    {
        $run = $dom->createElementNS(self::NS_W, 'w:r');

        $props = $baseProps !== null ? $baseProps->cloneNode(true) : $dom->createElementNS(self::NS_W, 'w:rPr');
        assert($props instanceof DOMElement);
        foreach (iterator_to_array($props->childNodes) as $child) {
            if ($child instanceof DOMElement && $child->localName === 'u') {
                $props->removeChild($child);
            }
        }
        if ($underline) {
            $u = $dom->createElementNS(self::NS_W, 'w:u');
            $u->setAttributeNS(self::NS_W, 'w:val', 'single');
            $before = null;
            foreach ($props->childNodes as $child) {
                if ($child instanceof DOMElement && in_array($child->localName, self::AFTER_UNDERLINE, true)) {
                    $before = $child;
                    break;
                }
            }
            $props->insertBefore($u, $before);
        }
        if ($props->hasChildNodes()) {
            $run->appendChild($props);
        }

        $t = $dom->createElementNS(self::NS_W, 'w:t');
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $t->appendChild($dom->createTextNode($text));
        $run->appendChild($t);

        return $run;
    }

    private function load(string $docxPath): DOMDocument
    {
        $zip = new ZipArchive;
        if ($zip->open($docxPath) !== true) {
            throw new RuntimeException('Unable to open the proposal document.');
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if ($xml === false) {
            throw new RuntimeException('The proposal document has no body.');
        }

        $dom = new DOMDocument;
        $dom->preserveWhiteSpace = true;
        if (! $dom->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('The proposal document could not be read.');
        }

        return $dom;
    }

    /**
     * Body paragraphs in reading order, including those inside tables.
     *
     * @return list<DOMElement>
     */
    private function paragraphs(DOMDocument $dom): array
    {
        $list = [];
        foreach ($this->xpath($dom)->query('//w:body//w:p') ?: [] as $p) {
            if ($p instanceof DOMElement) {
                $list[] = $p;
            }
        }

        return $list;
    }

    private function text(DOMElement $paragraph): string
    {
        $text = '';
        foreach ($this->xpath($paragraph->ownerDocument)->query('.//w:t|.//w:tab', $paragraph) ?: [] as $node) {
            $text .= $node->localName === 'tab' ? ' ' : $node->textContent;
        }

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private function xpath(?DOMDocument $dom): DOMXPath
    {
        $xp = new DOMXPath($dom ?? new DOMDocument);
        $xp->registerNamespace('w', self::NS_W);

        return $xp;
    }
}
