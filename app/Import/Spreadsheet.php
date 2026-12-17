<?php

namespace App\Import;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Options as CsvReaderOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Options as XlsxReaderOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Reads and writes import files without loading the whole workbook at once.
 */
class Spreadsheet
{
    /**
     * @return \Generator<int, array<int, mixed>>
     */
    public static function rows(string $path): \Generator
    {
        $reader = self::reader($path);
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                if (strcasecmp($sheet->getName(), 'Instructions') === 0) {
                    continue;
                }

                $number = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    $number++;
                    yield $number => $row->toArray();
                }

                break;
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * @return array<int, string>
     */
    public static function headers(string $path): array
    {
        foreach (self::rows($path) as $values) {
            if (self::isEmpty($values) || self::isNote($values)) {
                continue;
            }

            $headers = [];
            foreach ($values as $value) {
                $headers[] = self::headerLabel($value);
            }
            while ($headers !== [] && $headers[array_key_last($headers)] === '') {
                array_pop($headers);
            }

            return $headers;
        }

        return [];
    }

    public static function writeTemplate(string $type, string $format): string
    {
        $path = tempnam(sys_get_temp_dir(), 'import-template-');
        if ($path === false) {
            throw new \RuntimeException('Could not create a template file.');
        }

        $target = $path.'.'.$format;
        rename($path, $target);

        $headers = array_keys(Schema::fields($type));
        $note = Schema::note($type);

        if ($format === 'csv') {
            $writer = new CsvWriter;
            $writer->openToFile($target);
            $writer->addRow(Row::fromValues($headers));
            $writer->addRow(Row::fromValues([$note]));
            foreach (Schema::examples($type) as $example) {
                $writer->addRow(Row::fromValues($example));
            }
            $writer->close();

            return $target;
        }

        $writer = new XlsxWriter;
        $writer->openToFile($target);
        $writer->getCurrentSheet()->setName('Data');
        $writer->addRow(Row::fromValues($headers));
        $writer->addRow(Row::fromValues([$note]));
        foreach (Schema::examples($type) as $example) {
            $writer->addRow(Row::fromValues($example));
        }

        $writer->addNewSheetAndMakeItCurrent()->setName('Instructions');
        foreach (Schema::instructions($type) as $line) {
            $writer->addRow(Row::fromValues([$line]));
        }
        $writer->close();

        return $target;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    public static function isEmpty(array $values): bool
    {
        foreach ($values as $value) {
            if ($value instanceof \DateTimeInterface) {
                return false;
            }
            if (is_string($value) && trim($value) !== '') {
                return false;
            }
            if (is_int($value) || is_float($value) || is_bool($value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    public static function isNote(array $values): bool
    {
        foreach ($values as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_string($value)) {
                return false;
            }
            $text = trim($value);

            return $text !== '' && str_starts_with($text, '#');
        }

        return false;
    }

    public static function headerLabel(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = trim((string) ($value ?? ''));
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;

        return trim($text);
    }

    private static function reader(string $path): XlsxReader|CsvReader
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'xlsx') {
            $options = new XlsxReaderOptions;
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $options->SHOULD_FORMAT_DATES = false;

            return new XlsxReader($options);
        }

        $options = new CsvReaderOptions;
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;

        return new CsvReader($options);
    }
}
