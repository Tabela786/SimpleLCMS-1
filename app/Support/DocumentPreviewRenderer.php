<?php

namespace App\Support;

use App\Models\Document;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Builds a private, firm-scoped preview of one stored document.
 * Files never leave this server. Rendered HTML is escaped before it is cached.
 */
class DocumentPreviewRenderer
{
    private const MAX_ROWS = 200;

    private const MAX_COLS = 30;

    private const MAX_SHEETS = 8;

    private const MAX_SLIDES = 40;

    /**
     * @return array<string, mixed>
     */
    public function render(Document $document): array
    {
        $key = 'document-preview:'.$document->id.':'.($document->updated_at?->timestamp ?? 0).':'.($document->size_bytes ?? 0);

        return Cache::remember($key, 600, fn () => $this->build($document));
    }

    /**
     * @return array<string, mixed>
     */
    private function build(Document $document): array
    {
        $path = $document->s3_key;
        $name = $document->original_name ?: $document->name;
        $extension = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));

        $base = [
            'id' => $document->id,
            'name' => $document->name,
            'original_name' => $name,
            'extension' => $extension,
            'size_bytes' => $document->size_bytes,
            'download_url' => route('documents.download', $document),
            'view_url' => route('documents.view', $document),
        ];

        if (! $path || ! Storage::disk('local')->exists($path)) {
            return $base + ['kind' => 'fallback', 'message' => 'The file is not on the server. Download it if you still have a copy elsewhere.'];
        }

        $absolute = Storage::disk('local')->path($path);

        return match (true) {
            $extension === 'pdf' => $base + ['kind' => 'pdf'],
            in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp'], true) => $base + ['kind' => 'image'],
            $extension === 'docx' => $base + ['kind' => 'html', 'html' => $this->docxHtml($absolute)],
            $extension === 'xlsx' => $base + ['kind' => 'sheets', 'sheets' => $this->xlsxSheets($absolute)],
            in_array($extension, ['csv', 'tsv'], true) => $base + ['kind' => 'sheets', 'sheets' => $this->delimitedSheets($absolute, $extension === 'tsv' ? "\t" : ',')],
            $extension === 'pptx' => $base + ['kind' => 'slides', 'slides' => $this->pptxSlides($absolute)],
            in_array($extension, ['txt', 'md', 'json', 'xml', 'log', 'eml', 'rtf'], true) => $base + ['kind' => 'text', 'text' => $this->textPreview($absolute, $extension)],
            in_array($extension, ['doc', 'xls', 'ppt'], true) => $this->legacyOffice($base, $absolute, $document),
            default => $base + ['kind' => 'fallback', 'message' => 'This file type cannot be previewed here. Download it to open it on your computer.'],
        };
    }

    private function docxHtml(string $absolute): string
    {
        $xml = $this->zipEntry($absolute, 'word/document.xml');
        if ($xml === null) {
            return '<p>This Word file could not be read.</p>';
        }

        $document = @simplexml_load_string($xml);
        if ($document === false) {
            return '<p>This Word file could not be read.</p>';
        }

        $document->registerXPathNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $html = '';
        foreach ($document->xpath('//w:body/*') ?: [] as $node) {
            $html .= $this->docxBlock($node);
        }

        return $html !== '' ? $html : '<p>This Word file has no text to preview.</p>';
    }

    private function docxBlock(\SimpleXMLElement $node): string
    {
        $name = $node->getName();
        if ($name === 'tbl') {
            $rows = '';
            foreach ($node->xpath('.//w:tr') ?: [] as $row) {
                $cells = '';
                foreach ($row->xpath('./w:tc') ?: [] as $cell) {
                    $cells .= '<td>'.$this->docxRuns($cell).'</td>';
                }
                $rows .= '<tr>'.$cells.'</tr>';
            }

            return '<table>'.$rows.'</table>';
        }

        if ($name !== 'p') {
            return '';
        }

        $style = (string) ($node->xpath('./w:pPr/w:pStyle/@w:val')[0] ?? '');
        $text = $this->docxRuns($node);
        if ($text === '') {
            return '';
        }
        if (preg_match('/heading\s*([1-3])/i', $style, $heading) || preg_match('/^Heading([1-3])$/i', $style, $heading)) {
            $level = $heading[1];

            return "<h{$level}>{$text}</h{$level}>";
        }
        $numbered = $node->xpath('./w:pPr/w:numPr') ?: [];
        if ($numbered !== []) {
            return '<li>'.$text.'</li>';
        }

        return '<p>'.$text.'</p>';
    }

    private function docxRuns(\SimpleXMLElement $node): string
    {
        $node->registerXPathNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $html = '';
        foreach ($node->xpath('.//w:r') ?: [] as $run) {
            $text = '';
            foreach ($run->xpath('./w:t') ?: [] as $part) {
                $text .= (string) $part;
            }
            if ($text === '') {
                continue;
            }
            $escaped = e($text);
            if ($run->xpath('./w:rPr/w:b')) {
                $escaped = '<strong>'.$escaped.'</strong>';
            }
            if ($run->xpath('./w:rPr/w:i')) {
                $escaped = '<em>'.$escaped.'</em>';
            }
            $html .= $escaped;
        }

        return $html;
    }

    /**
     * @return list<array{name: string, rows: list<list<string>>, truncated: bool}>
     */
    private function xlsxSheets(string $absolute): array
    {
        $zip = new ZipArchive;
        if ($zip->open($absolute) !== true) {
            return [];
        }

        $shared = $this->sharedStrings($zip);
        $sheets = [];
        for ($i = 1; $i <= self::MAX_SHEETS; $i++) {
            $xml = $zip->getFromName('xl/worksheets/sheet'.$i.'.xml');
            if ($xml === false) {
                break;
            }
            $sheets[] = [
                'name' => 'Sheet '.$i,
                ...$this->sheetRows($xml, $shared),
            ];
        }
        $zip->close();

        return $sheets;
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
        $parsed = @simplexml_load_string($xml);
        if ($parsed === false) {
            return [];
        }
        $strings = [];
        foreach ($parsed->si as $item) {
            $strings[] = trim(strip_tags($item->asXML() ?: ''));
        }

        return $strings;
    }

    /**
     * @param  list<string>  $shared
     * @return array{rows: list<list<string>>, truncated: bool}
     */
    private function sheetRows(string $xml, array $shared): array
    {
        $parsed = @simplexml_load_string($xml);
        if ($parsed === false) {
            return ['rows' => [], 'truncated' => false];
        }
        $rows = [];
        $truncated = false;
        foreach ($parsed->sheetData->row as $row) {
            if (count($rows) >= self::MAX_ROWS) {
                $truncated = true;
                break;
            }
            $cells = [];
            foreach ($row->c as $cell) {
                if (count($cells) >= self::MAX_COLS) {
                    $truncated = true;
                    break;
                }
                $value = (string) ($cell->v ?? '');
                if ((string) ($cell['t'] ?? '') === 's') {
                    $value = $shared[(int) $value] ?? '';
                }
                $cells[] = $value;
            }
            $rows[] = $cells;
        }

        return ['rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * @return list<array{name: string, rows: list<list<string>>, truncated: bool}>
     */
    private function delimitedSheets(string $absolute, string $delimiter): array
    {
        $handle = fopen($absolute, 'r');
        if ($handle === false) {
            return [];
        }
        $rows = [];
        $truncated = false;
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            if (count($rows) >= self::MAX_ROWS) {
                $truncated = true;
                break;
            }
            $rows[] = array_slice(array_map(fn ($cell) => (string) $cell, $row), 0, self::MAX_COLS);
        }
        fclose($handle);

        return [['name' => 'Sheet 1', 'rows' => $rows, 'truncated' => $truncated]];
    }

    /**
     * @return list<array{number: int, text: string}>
     */
    private function pptxSlides(string $absolute): array
    {
        $zip = new ZipArchive;
        if ($zip->open($absolute) !== true) {
            return [];
        }
        $slides = [];
        for ($i = 1; $i <= self::MAX_SLIDES; $i++) {
            $xml = $zip->getFromName('ppt/slides/slide'.$i.'.xml');
            if ($xml === false) {
                break;
            }
            $text = trim(html_entity_decode(strip_tags(str_replace('</a:t>', "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8'));
            $slides[] = ['number' => $i, 'text' => $text !== '' ? $text : 'This slide has no text.'];
        }
        $zip->close();

        return $slides;
    }

    private function textPreview(string $absolute, string $extension): string
    {
        $raw = (string) file_get_contents($absolute, false, null, 0, 200000);
        if ($extension === 'rtf') {
            $raw = preg_replace('/\\\\[a-z]+-?\d* ?/i', '', $raw) ?? $raw;
            $raw = str_replace(['{', '}'], '', $raw);
        }

        return mb_substr($raw, 0, 200000);
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function legacyOffice(array $base, string $absolute, Document $document): array
    {
        $soffice = trim((string) shell_exec('command -v soffice 2>/dev/null'));
        if ($soffice === '') {
            return $base + [
                'kind' => 'fallback',
                'message' => 'This older Office file cannot be previewed on this server. Download it to open it on your computer.',
            ];
        }

        $cache = storage_path('app/previews/'.$document->id.'-'.($document->updated_at?->timestamp ?? 0).'.pdf');
        if (! is_file($cache)) {
            if (! is_dir(dirname($cache))) {
                mkdir(dirname($cache), 0750, true);
            }
            $out = dirname($cache);
            $command = escapeshellarg($soffice).' --headless --convert-to pdf --outdir '.escapeshellarg($out).' '.escapeshellarg($absolute);
            exec($command);
            $converted = $out.'/'.pathinfo($absolute, PATHINFO_FILENAME).'.pdf';
            if (is_file($converted)) {
                rename($converted, $cache);
            }
        }

        if (! is_file($cache)) {
            return $base + [
                'kind' => 'fallback',
                'message' => 'This older Office file could not be converted for preview. Download it to open it on your computer.',
            ];
        }

        return $base + ['kind' => 'pdf', 'view_url' => route('documents.preview-file', $document)];
    }

    private function zipEntry(string $absolute, string $entry): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($absolute) !== true) {
            return null;
        }
        $xml = $zip->getFromName($entry);
        $zip->close();

        return $xml === false ? null : $xml;
    }
}
