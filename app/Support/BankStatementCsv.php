<?php

namespace App\Support;

/**
 * Reads a bank CSV using a column map the firm chooses.
 *
 * The dummy Metro Bank file (Date, Description, Money In, Money Out,
 * Balance, dates as dd.mm.yyyy) is recognised on its own. Any other
 * header row is mapped by hand the first time. Dates are read as UK
 * dates: the first number is the day.
 */
class BankStatementCsv
{
    public const MAX_ROWS = 5000;

    /** @var array<string, list<string>> */
    private const ALIASES = [
        'date' => ['date', 'transaction date', 'posted date'],
        'description' => ['description', 'narrative', 'details', 'transaction description'],
        'money_in' => ['money in', 'paid in', 'credit'],
        'money_out' => ['money out', 'paid out', 'debit'],
        'balance' => ['balance', 'running balance'],
        'reference' => ['reference', 'ref'],
    ];

    /**
     * @return array{headers: list<string>, rows: list<array<string, string>>}
     */
    public static function table(string $contents): array
    {
        $contents = self::toUtf8($contents);
        $delimiter = self::delimiter($contents);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        $headers = fgetcsv($handle, 0, $delimiter);
        if ($headers === false || self::rowEmpty($headers)) {
            fclose($handle);

            return ['headers' => [], 'rows' => []];
        }

        $headers = array_map(fn ($h) => trim((string) $h), $headers);
        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            if (self::rowEmpty($row)) {
                continue;
            }
            $padded = array_pad($row, count($headers), '');
            $assoc = [];
            foreach ($headers as $i => $header) {
                if ($header === '') {
                    continue;
                }
                $assoc[$header] = trim((string) ($padded[$i] ?? ''));
            }
            $rows[] = $assoc;
            if (count($rows) > self::MAX_ROWS) {
                break;
            }
        }
        fclose($handle);

        return ['headers' => array_values(array_filter($headers, fn ($h) => $h !== '')), 'rows' => $rows];
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, string>|null
     */
    public static function guessMapping(array $headers): ?array
    {
        $map = [];
        $used = [];
        foreach (self::ALIASES as $field => $aliases) {
            foreach ($headers as $header) {
                $norm = self::normaliseHeader($header);
                if ($norm === '' || isset($used[$norm])) {
                    continue;
                }
                if (in_array($norm, $aliases, true)) {
                    $map[$field] = $header;
                    $used[$norm] = true;
                    break;
                }
            }
        }

        if (! isset($map['date'], $map['description'])) {
            return null;
        }
        if (! isset($map['money_in']) && ! isset($map['money_out'])) {
            return null;
        }

        return $map;
    }

    /**
     * @param  array<string, string|null>  $mapping
     * @param  list<array<string, string>>  $rows
     * @return array{lines: list<array<string, mixed>>, warnings: list<string>, closing_balance: ?string}
     */
    public static function mapRows(array $rows, array $mapping, ?string $asAtDate = null): array
    {
        $lines = [];
        $warnings = [];
        $previous = null;
        $closing = null;
        $seen = [];

        foreach ($rows as $index => $row) {
            $lineNo = $index + 2;
            $date = self::parseDate((string) ($row[$mapping['date']] ?? ''));
            if ($date === null) {
                $warnings[] = "Row {$lineNo} has a date that could not be read and was left out. Use a UK date such as 16.12.2026.";

                continue;
            }

            $in = self::parseAmount((string) ($row[$mapping['money_in'] ?? ''] ?? ''));
            $out = self::parseAmount((string) ($row[$mapping['money_out'] ?? ''] ?? ''));
            if ($in === null || $out === null) {
                $warnings[] = "Row {$lineNo} has an amount that could not be read and was left out.";

                continue;
            }
            if (bccomp($in, '0', 2) < 0) {
                $out = bcadd($out, ltrim($in, '-'), 2);
                $in = '0.00';
                $warnings[] = "Row {$lineNo} had a negative money-in figure. It was treated as money out.";
            }
            if (bccomp($out, '0', 2) < 0) {
                $in = bcadd($in, ltrim($out, '-'), 2);
                $out = '0.00';
                $warnings[] = "Row {$lineNo} had a negative money-out figure. It was treated as money in.";
            }

            $balance = null;
            if (! empty($mapping['balance'])) {
                $rawBalance = trim((string) ($row[$mapping['balance']] ?? ''));
                if ($rawBalance !== '') {
                    $balance = self::parseAmount($rawBalance);
                    if ($balance === null) {
                        $warnings[] = "Row {$lineNo} has a balance that could not be read.";
                    }
                }
            }

            $description = mb_substr(trim((string) ($row[$mapping['description']] ?? '')), 0, 1000);
            $reference = null;
            if (! empty($mapping['reference'])) {
                $reference = trim((string) ($row[$mapping['reference']] ?? ''));
                $reference = $reference !== '' ? mb_substr($reference, 0, 255) : null;
            }
            if ($reference === null) {
                $reference = self::referenceFromDescription($description);
            }

            $key = $date.'|'.$description.'|'.$in.'|'.$out;
            if (isset($seen[$key])) {
                $warnings[] = "Row {$lineNo} looks the same as an earlier row (same date, description and amounts).";
            }
            $seen[$key] = true;

            if ($asAtDate !== null && $date > $asAtDate) {
                $warnings[] = 'Row '.$lineNo.' is dated '.self::displayDate($date).', which is after the statement date '.self::displayDate($asAtDate).'.';
            }

            if ($balance !== null && $previous !== null) {
                $expected = bcsub(bcadd($previous, $in, 2), $out, 2);
                if (bccomp($expected, $balance, 2) !== 0) {
                    $warnings[] = 'Row '.$lineNo.' balance does not follow from the previous balance. Check that a line is not missing.';
                }
            }
            if ($balance !== null) {
                $previous = $balance;
                $closing = $balance;
            }

            if (bccomp($in, '0', 2) > 0 && bccomp($out, '0', 2) > 0) {
                $warnings[] = "Row {$lineNo} has both money in and money out. It cannot be matched automatically. Give it a reason.";
            }

            $lines[] = [
                'line_date' => $date,
                'description' => $description !== '' ? $description : 'Bank line',
                'money_in' => $in,
                'money_out' => $out,
                'balance' => $balance,
                'reference' => $reference,
                'sort_order' => count($lines),
            ];
        }

        return ['lines' => $lines, 'warnings' => $warnings, 'closing_balance' => $closing];
    }

    public static function parseDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $value = str_replace(['.', '/'], '-', $value);

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m)) {
            return self::validDate((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('/^(\d{1,2})-(\d{1,2})-(\d{4})$/', $value, $m)) {
            return self::validDate((int) $m[3], (int) $m[2], (int) $m[1]);
        }
        if (preg_match('/^(\d{1,2})-(\d{1,2})-(\d{2})$/', $value, $m)) {
            return self::validDate(2000 + (int) $m[3], (int) $m[2], (int) $m[1]);
        }

        return null;
    }

    public static function parseAmount(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || $value === '-' || strcasecmp($value, 'null') === 0) {
            return '0.00';
        }

        $negative = false;
        if (str_starts_with($value, '(') && str_ends_with($value, ')')) {
            $negative = true;
            $value = substr($value, 1, -1);
        }
        $value = str_replace(['£', ',', ' '], '', $value);
        if (str_starts_with($value, '+')) {
            $value = substr($value, 1);
        }
        if (str_starts_with($value, '-')) {
            $negative = true;
            $value = substr($value, 1);
        }
        if (! preg_match('/^\d+(\.\d+)?$/', $value)) {
            return null;
        }

        $normal = bcadd($value, '0', 2);

        return $negative ? bcsub('0.00', $normal, 2) : $normal;
    }

    public static function displayDate(string $iso): string
    {
        $parts = explode('-', $iso);

        return count($parts) === 3 ? $parts[2].'.'.$parts[1].'.'.$parts[0] : $iso;
    }

    private static function validDate(int $year, int $month, int $day): ?string
    {
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private static function referenceFromDescription(string $description): ?string
    {
        if (preg_match('/\bref(?:erence)?[:\s#-]*([A-Za-z0-9][A-Za-z0-9\/-]{2,})/i', $description, $m)) {
            return $m[1];
        }

        return null;
    }

    private static function normaliseHeader(string $header): string
    {
        $header = strtolower(trim($header));
        $header = str_replace(['£', '(', ')'], '', $header);
        $header = preg_replace('/\s+/', ' ', $header) ?? $header;

        return trim($header);
    }

    private static function delimiter(string $contents): string
    {
        $first = strtok($contents, "\r\n") ?: '';
        $commas = substr_count($first, ',');
        $semicolons = substr_count($first, ';');

        return $semicolons > $commas ? ';' : ',';
    }

    private static function toUtf8(string $contents): string
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $converted = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
            if (is_string($converted)) {
                return $converted;
            }
        }

        return $contents;
    }

    /** @param list<string|null> $row */
    private static function rowEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
