<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Models\Activity;
use App\Support\ArabicText;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\SimPlan;
use Modules\Inventory\Support\SimNumber;
use Throwable;

/**
 * Brings the "Numbers" tab of the SIM sheet (exported as CSV) in as SIM lines,
 * plans and notes. Callable without the console.
 *
 * It is idempotent on the normalised number: a number that already exists is
 * skipped, never updated. It writes straight through the models (there is no
 * user, so no Gate) inside one transaction, with activity recording off; a
 * dry run does the same work and rolls the transaction back.
 *
 * The "registered to" name columns are counted and never read into a value;
 * credential-looking columns are dropped by the CsvReader before any row is
 * built. Nothing personal reaches the report.
 */
final class SimLineImporter
{
    /**
     * Sheet header (as CsvReader::key) => the field it feeds. A null field is a
     * known column the import ignores.
     *
     * @var array<string, string|null>
     */
    private const array Columns = [
        'gh,q' => null,
        'الرقم' => 'number',
        'name' => 'holder',
        'city' => 'city',
        'center' => 'center',
        'اسم السلسلة' => 'chain',
        'حالة الخط' => 'status',
        'الحد الائتماني' => 'credit',
        'الرصيد' => 'balance',
        'الباقات' => 'plan',
        'تعديلات' => 'edits',
        'nots' => 'nots',
        'الاسم' => 'registered',
        'الكنية' => 'registered',
        'اسم الأب' => 'registered',
    ];

    private const string PlanPattern = '/^\s*(ميكس|منوعة)\s*(\d+)\s*(?:\((.*?)\))?/u';

    /** @var array<string, int|null> operator|name => plan id */
    private array $plans = [];

    /** @var array<string, int> folded city name or slug => id */
    private array $cities = [];

    /** @var array<int, array<string, int>> city id => folded center name => id */
    private array $centers = [];

    public function __construct(
        private readonly HolderResolver $holders,
        private readonly ValueMap $values,
    ) {}

    /**
     * @throws \RuntimeException when the file cannot be read
     */
    public function run(string $path, bool $dryRun): SimImportReport
    {
        $reader = CsvReader::open($path);
        $fields = $this->fieldsOf($reader);
        $this->plans = [];
        $this->loadPlaces();

        $c = new SimImportTally;

        $existing = array_flip(SimLine::query()->pluck('number')->all());
        $seen = [];

        Activity::withoutRecording(function () use ($reader, $fields, $c, &$existing, &$seen, $dryRun): void {
            DB::beginTransaction();

            try {
                foreach ($reader->rows() as $row) {
                    $c->read++;
                    $this->importRow($this->cells($row, $fields), $c, $existing, $seen);
                }

                $dryRun ? DB::rollBack() : DB::commit();
            } catch (Throwable $e) {
                DB::rollBack();

                throw $e;
            }
        });

        return new SimImportReport(
            dryRun: $dryRun,
            rowsRead: $c->read,
            created: $c->created,
            updated: 0,
            skipped: $c->skipped,
            unmatchedHolders: $c->holders,
            createdByStatus: $c->byStatus,
            invalidNumbers: $c->invalid,
            duplicatesInFile: $c->duplicates,
            needsReview: $c->review,
            unmatchedCities: $c->cityMiss,
            unmatchedCenters: $c->centerMiss,
            plansCreated: $c->plansCreated,
            planTextKept: $c->planText,
            creditUnreadable: $c->credit,
            balanceUnreadable: $c->balance,
            operatorMismatches: $c->mismatch,
            registeredNameRows: $c->registered,
            droppedHeaders: $reader->dropped(),
            emptyHeaders: $reader->droppedEmpty(),
            unknownHeaders: $this->unknownHeaders($reader),
        );
    }

    /**
     * Header as written => field, for the headers this import knows.
     *
     * @return array<string, string>
     */
    private function fieldsOf(CsvReader $reader): array
    {
        $fields = [];

        foreach ($reader->headers() as $header) {
            $field = self::Columns[CsvReader::key($header)] ?? null;

            if ($field !== null) {
                $fields[$header] = $field;
            }
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    private function unknownHeaders(CsvReader $reader): array
    {
        return array_values(array_filter(
            $reader->headers(),
            fn (string $header): bool => ! array_key_exists(CsvReader::key($header), self::Columns),
        ));
    }

    /**
     * A row as field => text. The registered-to columns are folded into one
     * flag and their text is dropped here.
     *
     * @param  array<string, string>  $row
     * @param  array<string, string>  $fields
     * @return array<string, string|bool>
     */
    private function cells(array $row, array $fields): array
    {
        $cells = ['registered' => false];

        foreach ($fields as $header => $field) {
            if ($field === 'registered') {
                $cells['registered'] = $cells['registered'] || ($row[$header] ?? '') !== '';
            } else {
                $cells[$field] = $row[$header] ?? '';
            }
        }

        return $cells;
    }

    /**
     * @param  array<string, string|bool>  $cells
     * @param  array<string, int>  $existing
     * @param  array<string, true>  $seen
     */
    private function importRow(array $cells, SimImportTally $c, array &$existing, array &$seen): void
    {
        $text = fn (string $field): string => (string) ($cells[$field] ?? '');

        if ($cells['registered'] === true) {
            $c->registered++;
        }

        $number = SimNumber::normalise($text('number'));
        $operator = $number === null ? null : SimNumber::operatorOf($number);

        if ($number === null || $operator === null) {
            $c->invalid++;

            return;
        }

        if (isset($seen[$number])) {
            $c->duplicates++;

            return;
        }

        $seen[$number] = true;

        if (isset($existing[$number])) {
            $c->skipped++;

            return;
        }

        $status = $this->values->simStatus($text('status'));

        if ($status === null) {
            $c->review++;

            return;
        }

        $chain = $text('chain');

        if (mb_strtolower($chain) === 'mtn' && $operator !== 'mtn') {
            $c->mismatch++;
        }

        [$employeeId, $label] = $this->holder($text('holder'), $c);
        $cityId = $this->city($text('city'), $c);
        $centerId = $this->center($text('center'), $cityId, $c);
        [$planId, $planNote] = $this->plan($text('plan'), $operator, $c);
        $credit = $this->money($text('credit'), $c->credit);
        $balance = $this->money($text('balance'), $c->balance);

        $notes = trim(implode("\n", array_filter([$planNote, $text('edits'), $text('nots')], fn (?string $part): bool => trim((string) $part) !== '')));

        SimLine::query()->create([
            'number' => $number,
            'operator' => $operator,
            'account_name' => $chain === '' ? null : mb_substr($chain, 0, 150),
            'status' => $status,
            'credit_limit' => $credit,
            'balance' => $balance,
            'plan_id' => $planId,
            'city_id' => $cityId,
            'center_id' => $centerId,
            'employee_id' => $employeeId,
            'holder_label' => $label,
            'notes' => $notes === '' ? null : $notes,
        ]);

        $c->created++;
        $c->byStatus[$status->value] = ($c->byStatus[$status->value] ?? 0) + 1;
    }

    /**
     * The employee, or else the text as a label; never both.
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function holder(string $name, SimImportTally $c): array
    {
        if ($name === '') {
            return [null, null];
        }

        $employeeId = $this->holders->resolve($name);

        if ($employeeId !== null) {
            return [$employeeId, null];
        }

        $c->holders++;

        return [null, mb_substr($name, 0, 150)];
    }

    private function city(string $name, SimImportTally $c): ?int
    {
        if ($name === '') {
            return null;
        }

        $id = $this->cities[$this->key($name)] ?? null;

        if ($id === null) {
            $c->cityMiss[$name] = ($c->cityMiss[$name] ?? 0) + 1;
        }

        return $id;
    }

    private function center(string $name, ?int $cityId, SimImportTally $c): ?int
    {
        if ($name === '') {
            return null;
        }

        $id = $cityId === null ? null : ($this->centers[$cityId][$this->key($name)] ?? null);

        if ($id === null) {
            $c->centerMiss[$name] = ($c->centerMiss[$name] ?? 0) + 1;
        }

        return $id;
    }

    /**
     * Cities by English name and by slug (never the nationwide pseudo-city) and
     * centers by either name within their city.
     */
    private function loadPlaces(): void
    {
        $this->cities = [];
        $this->centers = [];

        City::query()->where('slug', '!=', City::NATIONAL_SLUG)->get(['id', 'name_en', 'slug'])
            ->each(function (City $city): void {
                $this->cities[$this->key((string) $city->slug)] = $city->id;
            });

        City::query()->where('slug', '!=', City::NATIONAL_SLUG)->get(['id', 'name_en', 'slug'])
            ->each(function (City $city): void {
                $this->cities[$this->key((string) $city->name_en)] = $city->id;
            });

        Center::query()->whereNotNull('city_id')->get(['id', 'name_en', 'name_ar', 'city_id'])
            ->each(function (Center $center): void {
                foreach ([$center->name_en, $center->name_ar] as $name) {
                    if (trim((string) $name) !== '') {
                        $this->centers[(int) $center->city_id][$this->key((string) $name)] = $center->id;
                    }
                }
            });
    }

    /**
     * The plan a "الباقات" cell names, and the text of it to keep as a note.
     * Only the families "ميكس" and "منوعة" followed by a number make a plan;
     * any other text is a note.
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function plan(string $cell, string $operator, SimImportTally $c): array
    {
        if (trim($cell) === '') {
            return [null, null];
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $cell) ?: []), fn (string $line): bool => $line !== ''));

        foreach ($lines as $index => $line) {
            if (preg_match(self::PlanPattern, $line, $m) !== 1) {
                continue;
            }

            $planId = $this->planId($operator, $m[1].' '.$m[2], $m[3] ?? '', $c);
            unset($lines[$index]);
            $rest = implode("\n", $lines);

            if ($rest !== '') {
                $c->planText++;
            }

            return [$planId, $rest === '' ? null : $rest];
        }

        $c->planText++;

        return [null, implode("\n", $lines)];
    }

    private function planId(string $operator, string $name, string $inside, SimImportTally $c): int
    {
        $key = $operator.'|'.$name;

        if (isset($this->plans[$key])) {
            return $this->plans[$key];
        }

        $plan = SimPlan::query()->where('operator', $operator)->where('name', $name)->first();

        if ($plan === null) {
            ['data' => $data, 'sms' => $sms, 'minutes' => $minutes] = $this->allowance($inside);
            $plan = SimPlan::query()->create([
                'operator' => $operator, 'name' => $name, 'price' => null,
                'data' => $data, 'sms' => $sms, 'minutes' => $minutes, 'is_active' => true,
            ]);
            $c->plansCreated++;
        }

        return $this->plans[$key] = $plan->id;
    }

    /**
     * Data, SMS and minutes from the text in parentheses: "600-600-20"
     * (minutes-sms-GB) or "6GB,400msg,400min".
     *
     * @return array{data: string|null, sms: string|null, minutes: string|null}
     */
    private function allowance(string $inside): array
    {
        $out = ['data' => null, 'sms' => null, 'minutes' => null];
        $number = '(\d+(?:\.\d+)?)';

        if (preg_match('/^\s*'.$number.'\s*-\s*'.$number.'\s*-\s*'.$number.'\s*$/', $inside, $m) === 1) {
            return ['data' => $m[3].' GB', 'sms' => $m[2].' sms', 'minutes' => $m[1].' min'];
        }

        foreach (explode(',', $inside) as $part) {
            if (preg_match('/^\s*'.$number.'\s*(gb|msg|sms|min)\s*$/i', $part, $m) !== 1) {
                continue;
            }

            match (strtolower($m[2])) {
                'gb' => $out['data'] = $m[1].' GB',
                'min' => $out['minutes'] = $m[1].' min',
                default => $out['sms'] = $m[1].' sms',
            };
        }

        return $out;
    }

    /**
     * A plain number ("5,000") or the number inside parentheses
     * ("Basic Plan(5,000)"); anything else is null and counted.
     */
    private function money(string $cell, int &$unreadable): ?string
    {
        $cell = trim($cell);

        if ($cell === '') {
            return null;
        }

        $number = '-?\d[\d,]*(?:\.\d+)?';

        if (preg_match('/^('.$number.')$/', $cell, $m) !== 1 && preg_match('/\(\s*('.$number.')\s*\)/', $cell, $m) !== 1) {
            $unreadable++;

            return null;
        }

        $value = str_replace(',', '', $m[1]);

        if (abs((float) $value) > 99999999.99) {
            $unreadable++;

            return null;
        }

        return $value;
    }

    /**
     * A label as compared: folded, single-spaced.
     */
    private function key(string $label): string
    {
        return ArabicText::fold(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }
}
