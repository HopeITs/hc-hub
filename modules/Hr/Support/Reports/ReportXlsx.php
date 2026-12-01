<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Reports;

use App\Support\XlsxExport;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Any report as one .xlsx workbook, the HR app's multi-sheet Excel file: each
 * block of the report is a sheet (its title, a heading row, its rows).
 */
final class ReportXlsx
{
    /**
     * @param  list<array{title: string, headings: list<string>, rows: list<array<int, mixed>>}>  $sheets
     */
    public static function download(string $filename, array $sheets): StreamedResponse
    {
        return XlsxExport::sheets($filename, $sheets);
    }
}
