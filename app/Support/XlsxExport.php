<?php

declare(strict_types=1);

namespace App\Support;

use BackedEnum;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams an .xlsx workbook, the twin of CsvExport: same call shape, ISO dates, plain numbers,
 * bold heading row. Text is always written as a string cell, so nothing runs as a formula.
 * A workbook can hold several sheets (one per block of a report).
 */
final class XlsxExport
{
    public const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * One sheet, same arguments as CsvExport::download().
     *
     * @param  list<string>  $headings
     * @param  iterable<array<int, mixed>>  $rows
     * @param  list<list<string>>  $preamble  rows written before the heading row (e.g. the filters a file was cut with)
     */
    public static function download(string $filename, array $headings, iterable $rows, array $preamble = [], string $sheetName = ''): StreamedResponse
    {
        return self::sheets($filename, [['title' => $sheetName, 'headings' => $headings, 'rows' => $rows, 'preamble' => $preamble]]);
    }

    /**
     * A workbook with one sheet per block.
     *
     * @param  list<array{title: string, headings: list<string>, rows: iterable<array<int, mixed>>, preamble?: list<list<string>>}>  $sheets
     */
    public static function sheets(string $filename, array $sheets): StreamedResponse
    {
        return response()->streamDownload(fn () => self::write('php://output', $sheets), $filename, ['Content-Type' => self::CONTENT_TYPE]);
    }

    /**
     * The same workbook written to a file, for a console report.
     *
     * @param  list<array{title: string, headings: list<string>, rows: iterable<array<int, mixed>>, preamble?: list<list<string>>}>  $sheets
     */
    public static function store(string $path, array $sheets): void
    {
        self::write($path, $sheets);
    }

    /**
     * @param  list<array{title: string, headings: list<string>, rows: iterable<array<int, mixed>>, preamble?: list<list<string>>}>  $sheets
     */
    private static function write(string $target, array $sheets): void
    {
        $writer = new Writer;
        $writer->openToFile($target);
        $heading = new Style(fontBold: true);
        $used = [];

        foreach ($sheets as $index => $sheet) {
            $current = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $name = self::sheetName($sheet['title'], $index + 1);

            for ($copy = 2; in_array(mb_strtolower($name), $used, true); $copy++) {
                $name = mb_substr(self::sheetName($sheet['title'], $index + 1), 0, 28).' '.$copy;
            }

            $used[] = mb_strtolower($name);
            $current->setName($name);

            foreach ($sheet['preamble'] ?? [] as $line) {
                $writer->addRow(self::row($line));
            }

            $writer->addRow(self::row($sheet['headings'], $heading));

            foreach ($sheet['rows'] as $row) {
                $writer->addRow(self::row(array_values($row)));
            }
        }

        $writer->close();
    }

    /**
     * A sheet name Excel accepts: at most 31 characters, none of []:*?/\, not blank.
     */
    public static function sheetName(string $title, int $position): string
    {
        $name = trim(mb_substr(trim((string) preg_replace('/[\[\]:*?\/\\\\]/u', ' ', $title)), 0, 31), " '");

        return $name === '' ? 'Sheet'.$position : $name;
    }

    /**
     * One value as a cell: whole and decimal numbers stay numbers, dates are ISO, enums their value.
     */
    public static function cell(mixed $value): string|int|float
    {
        return match (true) {
            $value === null => '',
            is_int($value), is_float($value) => $value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            $value instanceof BackedEnum => (string) $value->value,
            is_bool($value) => $value ? 1 : 0,
            default => (string) $value,
        };
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private static function row(array $values, ?Style $style = null): Row
    {
        return new Row(array_map(fn (mixed $value): Cell => Cell::fromValue(self::cell($value), $style), array_values($values)));
    }
}
