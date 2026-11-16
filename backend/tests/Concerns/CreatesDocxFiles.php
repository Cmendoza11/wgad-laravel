<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Real (minimal) Word documents for upload tests: a zip package with a word/document.xml body.
 */
trait CreatesDocxFiles
{
    /**
     * @param  list<string>  $paragraphs
     */
    protected function docxUpload(string $name = 'proposal.docx', array $paragraphs = ['Project Background', 'The project trains women farmers in Bongabong.']): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->docxBytes($paragraphs));
    }

    /**
     * @param  list<string>  $paragraphs
     * @param  array<string, string>  $extraParts  extra zip entries (name => content), e.g. to build a malicious package
     */
    protected function docxBytes(array $paragraphs, array $extraParts = []): string
    {
        $body = implode('', array_map(
            fn (string $text) => '<w:p><w:r><w:t xml:space="preserve">'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r></w:p>',
            $paragraphs,
        ));
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>';

        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('word/document.xml', $xml);
        foreach ($extraParts as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
