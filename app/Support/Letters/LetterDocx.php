<?php

namespace App\Support\Letters;

use App\Support\DocumentMediaType;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\TemplateProcessor;
use ZipArchive;

/**
 * Reads and fills .docx files.
 *
 * Filling uses PHPWord's TemplateProcessor, which replaces ${fields} and
 * leaves every other run of text in the document alone. The source file
 * passed to merge() is not written back to.
 */
class LetterDocx
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public static function merge(string $sourcePath, array $values, string $destPath): void
    {
        $processor = new TemplateProcessor($sourcePath);

        foreach ($values as $key => $value) {
            $processor->setValue((string) $key, (string) $value);
        }

        $processor->saveAs($destPath);
    }

    /**
     * @param  list<string>  $lines
     */
    public static function writeLines(array $lines, string $path): void
    {
        $phpWord = new PhpWord;
        $section = $phpWord->addSection();

        foreach ($lines as $line) {
            $section->addText($line);
        }

        IOFactory::createWriter($phpWord, 'Word2007')->save($path);
    }

    public static function plainText(string $absolutePath): string
    {
        $zip = new ZipArchive;
        if ($zip->open($absolutePath) !== true) {
            return '';
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if (! is_string($xml) || $xml === '') {
            return '';
        }

        $xml = preg_replace('/<\/w:p>/', "\n", $xml) ?? $xml;
        $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    public static function assertValidUpload(UploadedFile $file): void
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if ($extension !== 'docx') {
            throw ValidationException::withMessages([
                'file' => 'Please upload a Word file (.docx).',
            ]);
        }

        $path = $file->getRealPath();
        if ($path === false || ! self::isDocxWithoutMacros($path)) {
            throw ValidationException::withMessages([
                'file' => 'That file could not be read as a Word document. Save it as a normal .docx without macros.',
            ]);
        }

        if (! DocumentMediaType::isStorable($file->getMimeType())) {
            throw ValidationException::withMessages([
                'file' => 'That file cannot be stored.',
            ]);
        }
    }

    public static function isDocxWithoutMacros(string $path): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return false;
        }

        $hasDocument = $zip->locateName('word/document.xml') !== false;
        $hasMacros = $zip->locateName('word/vbaProject.bin') !== false
            || $zip->locateName('word/vbaData.xml') !== false;
        $zip->close();

        return $hasDocument && ! $hasMacros;
    }

    public static function safeDownloadName(string $name): string
    {
        $name = preg_replace('/[\r\n]+/', ' ', $name) ?? '';
        $name = str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|'], '', $name);
        $name = preg_replace('/[\x00-\x1F\x7F]/', '', $name) ?? '';
        $name = trim($name);

        if ($name === '') {
            return 'letter.docx';
        }

        if (! str_ends_with(strtolower($name), '.docx')) {
            $name .= '.docx';
        }

        return mb_substr($name, 0, 180);
    }
}
