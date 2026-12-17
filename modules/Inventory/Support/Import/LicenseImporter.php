<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Models\Activity;
use App\Support\ArabicText;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Program;
use Modules\Inventory\Models\License;
use Throwable;

/**
 * Brings the "Kasper" tab of the licences sheet (exported as CSV) in as
 * licences. Callable without the console.
 *
 * It is idempotent on (legacy_source, legacy_row): a row already imported is
 * skipped, never updated. It writes straight through the model (there is no
 * user, so no Gate; the model's `encrypted` cast encrypts the key) inside one
 * transaction with activity recording off; a dry run does the same work and
 * rolls the transaction back.
 *
 * A key cell with no digit is a status word ("expired", "activated"), not a
 * key: the row is not imported and is counted under invalid by reason.
 *
 * A key is never printed, logged, stored anywhere but the licence row, or put
 * in an exception. The count of distinct keys uses an in-memory map of hashes
 * that is dropped when the run ends. The `user` column is read (CsvReader
 * keeps it by name) only to find an employee or to fill `holder_label`.
 */
final class LicenseImporter
{
    public const string Source = 'kasper';

    private const string DefaultProduct = 'Kaspersky';

    private const int SoonDays = 30;

    /**
     * Sheet header (as CsvReader::key) => the field it feeds.
     *
     * @var array<string, string>
     */
    private const array Columns = [
        'product' => 'product',
        'project' => 'program',
        'city' => 'city',
        'user' => 'holder',
        'key type' => 'type',
        'inneed?' => 'needed',
        'key' => 'key',
        'expiry date' => 'expiry',
    ];

    /** @var array<string, list<int>> folded program name or code => ids */
    private array $programs = [];

    public function __construct(
        private readonly HolderResolver $holders,
        private readonly CityResolver $cityResolver,
        private readonly ValueMap $values,
    ) {}

    /**
     * @throws \RuntimeException when the file cannot be read
     */
    public function run(string $path, bool $dryRun): LicenseImportReport
    {
        $reader = CsvReader::open($path, keep: ['user']);
        $fields = $this->fieldsOf($reader);
        $this->cityResolver->load();
        $this->loadPrograms();

        $c = new LicenseImportTally;
        $today = CarbonImmutable::today();
        $existing = array_flip(License::query()->where('legacy_source', self::Source)->pluck('legacy_row')->all());

        Activity::withoutRecording(function () use ($reader, $fields, $c, $today, $existing, $dryRun): void {
            DB::beginTransaction();

            try {
                foreach ($reader->rows() as $number => $row) {
                    $c->read++;
                    $this->importRow($number, $this->cells($row, $fields), $c, $today, $existing);
                }

                $dryRun ? DB::rollBack() : DB::commit();
            } catch (Throwable $e) {
                DB::rollBack();

                throw $e;
            }
        });

        $groups = $c->keyGroups;
        $c->keyGroups = [];

        return new LicenseImportReport(
            dryRun: $dryRun,
            rowsRead: $c->read,
            created: $c->created,
            skipped: $c->skipped,
            invalid: $c->invalid,
            invalidExpired: $c->invalidExpired,
            invalidActivated: $c->invalidActivated,
            invalidOther: $c->invalidOther,
            datesUnreadable: $c->dateUnreadable,
            byProduct: $c->byProduct,
            expired: $c->expired,
            expiringSoon: $c->soon,
            later: $c->later,
            noDate: $c->noDate,
            distinctKeys: count($groups),
            largestKeyGroup: $groups === [] ? 0 : max($groups),
            needed: $c->needed,
            notNeeded: $c->notNeeded,
            needUnknown: $c->needUnknown,
            holdersMatched: $c->holderMatched,
            holdersLabelled: $c->holderLabelled,
            holdersEmpty: $c->holderEmpty,
            unmatchedCities: $c->cityMiss,
            unmatchedPrograms: $c->programMiss,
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
     * @param  array<string, string>  $row
     * @param  array<string, string>  $fields
     * @return array<string, string>
     */
    private function cells(array $row, array $fields): array
    {
        $cells = [];

        foreach ($fields as $header => $field) {
            $cells[$field] = $row[$header] ?? '';
        }

        return $cells;
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<int, int>  $existing  legacy_row => (position)
     */
    private function importRow(int $number, array $cells, LicenseImportTally $c, CarbonImmutable $today, array $existing): void
    {
        $text = fn (string $field): string => $cells[$field] ?? '';
        $key = $text('key');

        if ($key === '' || preg_match('/\d/', $key) !== 1) {
            $c->invalid++;

            match ($key === '' ? 'empty' : $this->values->keyMarker($key)) {
                'expired' => $c->invalidExpired++,
                'activated' => $c->invalidActivated++,
                'empty' => null,
                default => $c->invalidOther++,
            };

            return;
        }

        $hash = hash('sha256', $key);
        $c->keyGroups[$hash] = ($c->keyGroups[$hash] ?? 0) + 1;

        $product = mb_substr($text('product') !== '' ? $text('product') : self::DefaultProduct, 0, 100);
        $c->byProduct[$product] = ($c->byProduct[$product] ?? 0) + 1;

        $expiresAt = $this->expiry($text('expiry'), $c, $today);
        $need = $this->values->inNeed($text('needed'));
        $need['needed'] ? $c->needed++ : $c->notNeeded++;
        $need['known'] || $c->needUnknown++;

        $programId = $this->program($text('program'), $c);
        $cityId = $this->city($text('city'), $c);
        [$employeeId, $label] = $this->holder($text('holder'), $c);

        if (isset($existing[$number])) {
            $c->skipped++;

            return;
        }

        License::query()->create([
            'product' => $product,
            'type' => $text('type') === '' ? null : mb_substr($text('type'), 0, 50),
            'license_key' => $key,
            'expires_at' => $expiresAt,
            'program_id' => $programId,
            'city_id' => $cityId,
            'employee_id' => $employeeId,
            'holder_label' => $label,
            'is_needed' => $need['needed'],
            'legacy_source' => self::Source,
            'legacy_row' => $number,
        ]);

        $c->created++;
    }

    /**
     * dd/mm/yyyy, d/m/yyyy or yyyy-mm-dd; an empty cell is "no date", any
     * other text is unreadable (null, counted).
     */
    private function expiry(string $cell, LicenseImportTally $c, CarbonImmutable $today): ?CarbonImmutable
    {
        if ($cell === '') {
            $c->noDate++;

            return null;
        }

        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $cell, $m) === 1) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $cell, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            $c->dateUnreadable++;
            $c->noDate++;

            return null;
        }

        if (! checkdate($month, $day, $year)) {
            $c->dateUnreadable++;
            $c->noDate++;

            return null;
        }

        $date = CarbonImmutable::create($year, $month, $day)->startOfDay();

        match (true) {
            $date->lt($today) => $c->expired++,
            $date->lte($today->addDays(self::SoonDays)) => $c->soon++,
            default => $c->later++,
        };

        return $date;
    }

    /**
     * The employee, or else the text as a label; never both.
     *
     * @return array{0: int|null, 1: string|null}
     */
    private function holder(string $name, LicenseImportTally $c): array
    {
        if ($name === '') {
            $c->holderEmpty++;

            return [null, null];
        }

        $employeeId = $this->holders->resolve($name);

        if ($employeeId !== null) {
            $c->holderMatched++;

            return [$employeeId, null];
        }

        $c->holderLabelled++;

        return [null, mb_substr($name, 0, 150)];
    }

    private function city(string $name, LicenseImportTally $c): ?int
    {
        if ($name === '') {
            return null;
        }

        $id = $this->cityResolver->resolve($name);

        if ($id === null) {
            $c->cityMiss[$name] = ($c->cityMiss[$name] ?? 0) + 1;
        }

        return $id;
    }

    private function program(string $name, LicenseImportTally $c): ?int
    {
        if ($name === '') {
            return null;
        }

        $ids = $this->programs[$this->key($name)] ?? [];

        if (count($ids) !== 1) {
            $c->programMiss[$name] = ($c->programMiss[$name] ?? 0) + 1;

            return null;
        }

        return $ids[0];
    }

    /**
     * Programs by folded name and by folded code; only a unique match counts.
     */
    private function loadPrograms(): void
    {
        $this->programs = [];

        Program::query()->get(['id', 'name', 'code'])->each(function (Program $program): void {
            foreach ([$program->name, $program->code] as $label) {
                $key = $this->key((string) $label);

                if ($key !== '' && ! in_array($program->id, $this->programs[$key] ?? [], true)) {
                    $this->programs[$key][] = $program->id;
                }
            }
        });
    }

    private function key(string $label): string
    {
        return ArabicText::fold(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }
}
