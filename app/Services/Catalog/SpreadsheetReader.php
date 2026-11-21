<?php

namespace App\Services\Catalog;

use DateTimeInterface;
use Generator;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;

/**
 * Streams rows from the first sheet of a CSV, XLSX or ODS file as lists of trimmed strings.
 * Streaming keeps memory flat for large catalogs.
 */
class SpreadsheetReader
{
    /**
     * @return array{headers: list<string>, rows: list<list<string>>, total: int}
     */
    public function preview(string $path, string $extension, int $sampleSize = 5): array
    {
        $headers = null;
        $rows = [];
        $total = 0;

        foreach ($this->rows($path, $extension) as $row) {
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
        ];
    }

    /**
     * Every non-empty row, the header row included, keyed by its 1-based row number in the file.
     *
     * @return Generator<int, list<string>>
     */
    public function rows(string $path, string $extension): Generator
    {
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
