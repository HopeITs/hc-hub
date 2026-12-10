<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Attendance;

use App\Support\XlsxExport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The printed Monthly TimeSheet and Monthly Summary as an .xlsx workbook, in the words of the
 * paper form (Arabic): an overview sheet with one row per person when more than one is chosen,
 * then a timesheet sheet and a summary sheet for each person. The figures are the ones the print
 * shows (already worked out by Timesheet), written as values.
 *
 * @phpstan-import-type Item from Grouping
 */
class TimesheetXlsx
{
    /**
     * @param  Collection<int, Item>  $sheets
     */
    public function download(Collection $sheets, CarbonImmutable $month, bool $draft): StreamedResponse
    {
        $workbook = [];

        if ($sheets->count() > 1) {
            $workbook[] = $this->overview($sheets, $month, $draft);
        }

        foreach ($sheets as $item) {
            $workbook[] = $this->timesheet($item, $month, $draft);
            $workbook[] = $this->summary($item, $month, $draft);
        }

        return XlsxExport::sheets('timesheets-'.$month->format('Y-m').'.xlsx', $workbook);
    }

    /**
     * @param  array<string, int|string>  $replace
     */
    private function t(string $key, array $replace = []): string
    {
        return (string) __('hr_attendance.form.'.$key, $replace, 'ar');
    }

    private function monthName(CarbonImmutable $month): string
    {
        $arabic = $month->copy();
        $arabic->locale('ar');

        return $arabic->translatedFormat('F');
    }

    /**
     * @param  Collection<int, Item>  $sheets
     * @return array{title: string, headings: list<string>, rows: list<array<int, mixed>>, preamble: list<list<string>>}
     */
    private function overview(Collection $sheets, CarbonImmutable $month, bool $draft): array
    {
        return [
            'title' => 'Overview',
            'preamble' => [[$this->t('title').' · '.$month->format('Y-m').($draft ? ' · '.$this->t('draft') : '')]],
            'headings' => [
                $this->t('employee-id'), $this->t('volunteer'), $this->t('department'), $this->t('working-days'),
                $this->t('overtime'), $this->t('free-days'), $this->t('total-leave-hours'), '?',
            ],
            'rows' => array_values($sheets->map(function (array $item): array {
                $totals = $item['sheet']['totals'];
                $placement = $item['sheet']['placement'];

                return [
                    $item['employee']->id,
                    $item['employee']->nameForLocale('ar'),
                    $placement['program'] ?? $placement['department'] ?? '',
                    $totals['working_days'],
                    $totals['overtime_hours'],
                    $totals['overtime_days'],
                    $totals['leave_hours'],
                    $totals['to_decide'],
                ];
            })->all()),
        ];
    }

    /**
     * @param  Item  $item
     * @return array{title: string, headings: list<string>, rows: list<array<int, mixed>>, preamble: list<list<string>>}
     */
    private function timesheet(array $item, CarbonImmutable $month, bool $draft): array
    {
        $employee = $item['employee'];
        $sheet = $item['sheet'];
        $totals = $sheet['totals'];
        $placement = $sheet['placement'];

        $rows = array_map(fn (array $row): array => [
            $row['day'], $row['date'], $row['type'], $row['leave_hours'], $row['overtime'],
            $row['working_days'] ?? '?', $row['note'],
        ], FormRows::for($sheet));

        $rows[] = [$this->t('monthly-total'), '', $this->t('total-leave-hours'), $totals['leave_hours'], $totals['overtime_hours'], $totals['working_days'], ''];

        return [
            'title' => 'TS '.$employee->id,
            'preamble' => [
                [$this->t('title').($draft ? ' · '.$this->t('draft') : '')],
                [$this->t('volunteer'), $employee->nameForLocale('ar'), $this->t('employee-id'), (string) $employee->id],
                [$this->t('month-year'), $this->monthName($month).' '.$month->year, $this->t('daily-hours'), (string) $sheet['daily_hours']],
                [$this->t('position'), (string) $placement['position'], $this->t('department'), (string) ($placement['program'] ?? $placement['department'] ?? '')],
            ],
            'headings' => [
                $this->t('day'), $this->t('date'), $this->t('leave-type'), $this->t('leave-hours'),
                $this->t('overtime'), $this->t('working-days'), $this->t('notes'),
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  Item  $item
     * @return array{title: string, headings: list<string>, rows: list<array<int, mixed>>, preamble: list<list<string>>}
     */
    private function summary(array $item, CarbonImmutable $month, bool $draft): array
    {
        $employee = $item['employee'];
        $sheet = $item['sheet'];
        $totals = $sheet['totals'];

        $rows = [
            [$this->t('total-working-days'), $totals['working_days']],
            [$this->t('total-overtime'), $totals['overtime_hours']],
            [$this->t('free-days'), $totals['overtime_days']],
            [$this->t('leave-consumed'), $totals['leave_hours']],
        ];

        $balances = array_map(fn (array $balance): array => [
            $balance['type']?->name_ar ?: $balance['type']?->name_en,
            $balance['entitled_days'],
            $balance['month_hours'],
            $balance['month_days'],
            $balance['exceeded'] ? '—' : $this->t('days-and-hours', ['days' => $balance['remaining_days'], 'hours' => $balance['remaining_rest_hours']]),
            $balance['exceeded'] ? $this->t('exceeded') : $this->t('within'),
        ], $sheet['balances']);

        return [
            'title' => 'SUM '.$employee->id,
            'preamble' => [
                [$this->t('summary-title').($draft ? ' · '.$this->t('draft') : '')],
                [$this->t('volunteer'), $employee->nameForLocale('ar'), $this->t('employee-id'), (string) $employee->id],
                [$this->t('month-year'), $this->monthName($month).' '.$month->year],
                ...array_map(fn (array $row): array => [$row[0], (string) $row[1]], $rows),
                [$this->t('balances')],
            ],
            'headings' => [
                $this->t('balance-type'), $this->t('balance-entitled'), $this->t('balance-month-hours'),
                $this->t('balance-month-days'), $this->t('balance-remaining'), $this->t('balance-status'),
            ],
            'rows' => $balances,
        ];
    }
}
