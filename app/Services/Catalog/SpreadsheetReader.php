<?php

namespace App\Services\Catalog;

use DateTimeInterface;
use Generator;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;
use ZipArchive;

/**
 * Streams rows from the first sheet of a CSV, XLSX or ODS file as lists of trimmed strings.
 * Streaming keeps memory flat for large catalogs.
 */
class SpreadsheetReader
{
    /** Rows looked at to find the header row (a file may start with a title and blank lines). */
    private const LOOKAHEAD = 12;

    /** Largest XLSX or ODS once unpacked (uploads are at most 10 MB): a tiny file can unpack to gigabytes. */
    private const MAX_UNPACKED_BYTES = 300 * 1024 * 1024;

    /**
     * @return array{headers: list<string>, rows: list<list<string>>, total: int, headerRow: int}
     */
    public function preview(string $path, string $extension, int $sampleSize = 5): array
    {
        $headers = null;
        $rows = [];
        $total = 0;
        $headerRow = $this->headerRow($path, $extension);

        foreach ($this->rows($path, $extension) as $number => $row) {
            if ($number < $headerRow) {
                continue;
            }

            if ($headers === null) {
                $headers = $row;

                continue;
            }

            $total++;

            if (count($rows) < $sampleSize) {
                $rows[] = $row;
            }
        }

        if ($headers === null || array_filter($headers, fn (string $cell): bool => $cell !== '') === []) {
            throw new RuntimeException('The file has no header row.');
        }

        $width = count($headers);

        return [
            'headers' => array_map(fn (string $header, int $index): string => $header !== '' ? $header : '#'.($index + 1), $headers, array_keys($headers)),
            'rows' => array_map(fn (array $row): array => array_slice(array_pad($row, $width, ''), 0, $width), $rows),
            'total' => $total,
            'headerRow' => $headerRow,
        ];
    }

    /**
     * The number of the row that holds the column names. Files often start with a title or a date on a line of its own:
     * the header is the first of the opening rows that is nearly as full as the fullest one.
     */
    public function headerRow(string $path, string $extension): int
    {
        $leading = [];

        foreach ($this->rows($path, $extension) as $number => $cells) {
            $leading[$number] = count(array_filter($cells, fn (string $cell): bool => $cell !== ''));

            if (count($leading) >= self::LOOKAHEAD) {
                break;
            }
        }

        if ($leading === []) {
            return 1;
        }

        $widest = max($leading);

        if ($widest < 2) {
            return (int) array_key_first($leading);
        }

        foreach ($leading as $number => $filled) {
            if ($filled >= max(2, (int) ceil($widest * 0.6))) {
                return $number;
            }
        }

        return (int) array_key_first($leading);
    }

    /**
     * Every non-empty row, the header row included, keyed by its 1-based row number in the file.
     *
     * @return Generator<int, list<string>>
     */
    public function rows(string $path, string $extension): Generator
    {
        $this->refuseOversized($path, strtolower($extension));
        $reader = $this->readerFor($path, strtolower($extension));
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $number = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $number++;
                    $cells = array_map(self::cellToString(...), $row->toArray());

                    if ($number === 1 && isset($cells[0])) {
                        $cells[0] = preg_replace('/^\x{FEFF}/u', '', $cells[0]) ?? $cells[0];
                    }

                    if (array_filter($cells, fn (string $cell): bool => $cell !== '') === []) {
                        continue;
                    }

                    yield $number => $cells;
                }

                break; // first sheet only
            }
        } finally {
            $reader->close();
        }
    }

    private function refuseOversized(string $path, string $extension): void
    {
        $zip = new ZipArchive;

        if (! in_array($extension, ['xlsx', 'ods'], true) || $zip->open($path, ZipArchive::RDONLY) !== true) {
            return;
        }

        $unpacked = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $unpacked += (int) ($zip->statIndex($index)['size'] ?? 0);
        }

        $zip->close();

        if ($unpacked > self::MAX_UNPACKED_BYTES) {
            throw new RuntimeException('The file is too large once unpacked.');
        }
    }

    private function readerFor(string $path, string $extension): CsvReader|OdsReader|XlsxReader
    {
        return match ($extension) {
            'xlsx' => new XlsxReader,
            'ods' => new OdsReader,
            'csv', 'txt' => new CsvReader(new CsvOptions(FIELD_DELIMITER: $this->sniffDelimiter($path))),
            default => throw new RuntimeException("Unsupported spreadsheet type [{$extension}]."),
        };
    }

    /**
     * Excel in Georgian/Russian locales saves CSV with ";" — pick whichever separator the header line uses most.
     */
    private function sniffDelimiter(string $path): string
    {
        $handle = fopen($path, 'r');
        $line = $handle === false ? '' : (string) fgets($handle);

        if ($handle !== false) {
            fclose($handle);
        }

        $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    private static function cellToString(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_float($value) => rtrim(rtrim(sprintf('%.4F', $value), '0'), '.'),
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_scalar($value) => trim((string) $value),
            default => '',
        };
    }
}
