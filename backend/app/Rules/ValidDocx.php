<?php

namespace App\Rules;

use App\Services\Gad\DocxSections;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * The upload really is a Word .docx (a zip package with a document body), not another file renamed to .docx,
 * and its body is small enough for the section parser and the AI scorer to read.
 */
class ValidDocx implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            return; // the "file" rule reports this
        }

        $zip = new ZipArchive;
        if ($zip->open($value->getRealPath()) !== true) {
            $fail('The file is not a valid Word document. Open it in Word and save it as .docx.');

            return;
        }

        $body = $zip->statName('word/document.xml');
        $zip->close();

        if ($body === false) {
            $fail('The file is not a valid Word document. Open it in Word and save it as .docx.');
        } elseif ($body['size'] > DocxSections::MAX_DOCUMENT_XML_BYTES) {
            $fail('The document is too large to evaluate. Remove embedded content or split it, then try again.');
        }
    }
}
