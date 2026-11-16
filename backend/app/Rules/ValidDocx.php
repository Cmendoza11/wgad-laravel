<?php

namespace App\Rules;

use App\Services\Gad\DocxSections;
use App\Support\Audit;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * The upload really is a plain Word .docx and is safe to store, parse and hand back to other users:
 *  - a zip package (checked by its first bytes, not its name) declaring a Word document body;
 *  - no macros (.docm content, vbaProject), ActiveX controls, OLE objects or executables inside;
 *  - no remote template or other externally loaded part (template injection);
 *  - no DOCTYPE/ENTITY declarations in its XML (XXE, entity expansion);
 *  - no zip tricks: path traversal names, encrypted entries, too many entries or a decompression bomb;
 *  - a body small enough for the section parser and the AI scorer to read.
 * Every refusal is written to the audit log.
 */
class ValidDocx implements ValidationRule
{
    private const MAX_ENTRIES = 2000;

    /** Total size of the package once unpacked. */
    private const MAX_UNCOMPRESSED_BYTES = 150 * 1024 * 1024;

    /** Unpacked size over packed size; real documents stay far below this. */
    private const MAX_COMPRESSION_RATIO = 150;

    private const BODY_CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';

    private const DANGEROUS_EXTENSIONS = ['exe', 'dll', 'com', 'scr', 'bat', 'cmd', 'ps1', 'vbs', 'vbe', 'js', 'jse', 'wsf', 'hta', 'msi', 'jar', 'lnk', 'php', 'phar', 'sh'];

    /** Relationship types that make Word load a part from somewhere else when the file is opened. */
    private const EXTERNAL_LOADS = ['attachedTemplate', 'oleObject', 'subDocument', 'frame', 'control'];

    private const NOT_WORD = 'The file is not a valid Word document. Open it in Word and save it as .docx.';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            return; // the "file" rule reports this
        }

        $problem = $this->inspect($value);
        if ($problem !== null) {
            Audit::log('upload_rejected', $problem['reason'].' ('.mb_substr($value->getClientOriginalName(), 0, 120).')');
            $fail($problem['message']);
        }
    }

    /**
     * @return array{reason: string, message: string}|null null when the file is acceptable
     */
    private function inspect(UploadedFile $file): ?array
    {
        $path = $file->getRealPath();
        $unsafe = fn (string $reason) => ['reason' => $reason, 'message' => 'The document was refused for security reasons: '.$reason.'. Save a clean copy as .docx and try again.'];
        $invalid = fn (string $reason) => ['reason' => $reason, 'message' => self::NOT_WORD];

        if (strtolower($file->getClientOriginalExtension()) !== 'docx') {
            return $invalid('not a .docx file name');
        }
        if (file_get_contents($path, false, null, 0, 4) !== "PK\x03\x04") {
            return $invalid('not a zip package');
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return $invalid('unreadable zip package');
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                return $unsafe('it contains too many parts');
            }

            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if ($entry === false) {
                    return $invalid('unreadable zip entry');
                }
                $name = $entry['name'];
                $lower = strtolower($name);
                $total += $entry['size'];

                if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, ':') || str_contains($name, "\0")) {
                    return $unsafe('it contains a part with an unsafe path');
                }
                if (($entry['encryption_method'] ?? 0) !== 0) {
                    return $unsafe('it is encrypted or password-protected');
                }
                if (str_contains($lower, 'vbaproject') || str_starts_with($lower, 'word/activex/')) {
                    return $unsafe('it contains macros or ActiveX controls');
                }
                if (str_starts_with($lower, 'word/embeddings/') && str_ends_with($lower, '.bin')) {
                    return $unsafe('it contains an embedded OLE object');
                }
                if (in_array(pathinfo($lower, PATHINFO_EXTENSION), self::DANGEROUS_EXTENSIONS, true)) {
                    return $unsafe('it contains an executable or script file');
                }
            }

            if ($total > self::MAX_UNCOMPRESSED_BYTES || $total > max(1, $file->getSize()) * self::MAX_COMPRESSION_RATIO) {
                return $unsafe('it expands to an abnormal size');
            }

            $types = $zip->getFromName('[Content_Types].xml');
            $body = $zip->statName('word/document.xml');
            if ($types === false || $body === false || ! str_contains($types, self::BODY_CONTENT_TYPE)) {
                return $invalid('no Word document body');
            }
            if (stripos($types, 'macroEnabled') !== false) {
                return $unsafe('it is a macro-enabled document');
            }
            if ($body['size'] > DocxSections::MAX_DOCUMENT_XML_BYTES) {
                return ['reason' => 'document body too large', 'message' => 'The document is too large to evaluate. Remove embedded content or split it, then try again.'];
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $lower = strtolower($name);
                $isRels = str_ends_with($lower, '.rels');
                if (! $isRels && $lower !== 'word/document.xml' && $lower !== '[content_types].xml') {
                    continue;
                }

                // Declarations sit at the top of an XML part; a DOCTYPE or ENTITY there is never legitimate in OOXML.
                $head = (string) $zip->getFromName($name, $isRels ? 0 : 8192);
                if (stripos($head, '<!DOCTYPE') !== false || stripos($head, '<!ENTITY') !== false) {
                    return $unsafe('it contains XML entity declarations');
                }
                if ($isRels && $this->loadsExternalPart($head)) {
                    return $unsafe('it loads a template or object from an external address');
                }
            }
        } finally {
            $zip->close();
        }

        return null;
    }

    /**
     * A relationship with TargetMode="External" whose type makes Word fetch and run or embed the target
     * (remote template injection). Plain hyperlinks are fine.
     */
    private function loadsExternalPart(string $rels): bool
    {
        if (! preg_match_all('/<Relationship\b[^>]*>/i', $rels, $matches)) {
            return false;
        }

        foreach ($matches[0] as $relationship) {
            if (stripos($relationship, 'TargetMode="External"') === false && stripos($relationship, "TargetMode='External'") === false) {
                continue;
            }
            foreach (self::EXTERNAL_LOADS as $type) {
                if (preg_match('/Type=["\'][^"\']*\/'.$type.'["\']/i', $relationship)) {
                    return true;
                }
            }
        }

        return false;
    }
}
