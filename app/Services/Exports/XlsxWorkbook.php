<?php

namespace App\Services\Exports;

use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Writes an .xlsx file sheet by sheet: a bold header row, then plain values.
 * Money goes in as GEL numbers (not text), so the owner can sum and chart it in Excel.
 */
class XlsxWorkbook
{
    private Writer $writer;

    private bool $hasSheet = false;

    public readonly string $path;

    public function __construct()
    {
        $this->path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'businessos-'.Str::random(20).'.xlsx';
        $this->writer = new Writer;
        $this->writer->openToFile($this->path);
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<string|int|float|null>>  $rows
     * @param  list<float>  $widths  Column widths in characters, in header order.
     */
    public function sheet(string $name, array $headers, iterable $rows, array $widths = []): self
    {
        $sheet = $this->hasSheet ? $this->writer->addNewSheetAndMakeItCurrent() : $this->writer->getCurrentSheet();
        $this->hasSheet = true;

        // Excel limits sheet names to 31 characters and forbids a few symbols.
        $sheet->setName(mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $name), 0, 31));

        foreach ($widths as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }

        $this->writer->addRow(Row::fromValuesWithStyle($headers, (new Style)->withFontBold(true)));

        foreach ($rows as $row) {
            $this->writer->addRow(new Row(array_map(self::cell(...), $row)));
        }

        return $this;
    }

    /**
     * Text always stays text. Left to itself the library turns anything starting with "=" into a live formula, and
     * buyer names, notes and product names come from outside.
     */
    private static function cell(string|int|float|null $value): Cell
    {
        return is_string($value) && $value !== '' ? new StringCell($value) : Cell::fromValue($value);
    }

    /**
     * Finishes the file and returns its path.
     */
    public function save(): string
    {
        $this->writer->close();

        return $this->path;
    }

    /**
     * Tetri → GEL as a number for a spreadsheet cell.
     */
    public static function gel(int $tetri): float
    {
        return round($tetri / 100, 2);
    }
}
