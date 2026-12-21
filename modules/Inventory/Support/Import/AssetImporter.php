<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Models\Activity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\Import\Profiles\CamerasProfile;
use Modules\Inventory\Support\Import\Profiles\CityTabProfile;
use Modules\Inventory\Support\Import\Profiles\CommunicationProfile;
use Modules\Inventory\Support\Import\Profiles\ExtraLaptopsProfile;
use Modules\Inventory\Support\Import\Profiles\StudyZoneLaptopsProfile;
use Modules\Inventory\Support\Import\Profiles\TabProfile;
use RuntimeException;
use Throwable;

/**
 * Brings one tab of the legacy inventory sheet (a CSV export) in as assets,
 * custodies and disposals (I10). Callable without the console.
 *
 * Every write goes through the Actions (AssetRowWriter), as the given
 * account, which must hold `inventory.import`; the Actions' own gates
 * (`inventory.manage`, `inventory.assign`, and with an approver
 * `inventory.dispose`) are checked up front in every city the file names.
 * Activity recording is off, so nobody is notified about old hand-overs or
 * sales. One transaction holds the run (a dry run rolls it back) and each row
 * has its own savepoint, so a refused row leaves nothing behind.
 *
 * One serial is one asset across tabs. A city tab places it (location,
 * status, holder); any other tab adds detail and places only what no city
 * tab lists. When the other tab came first, the city tab takes the asset
 * over if it sits at the same city and center and nobody touched it since;
 * otherwise the city row waits for review (a city never changes outside a
 * transfer). A city row whose serial an earlier city tab already listed
 * waits for review too. Sold / disposed rows become approved disposals only with an
 * approver (invariant 6); without one they are deferred.
 *
 * Idempotent: a row whose asset this tab already wrote, or whose detail is
 * already there, is skipped. A row the value map does not understand is
 * listed for review and not imported; nothing becomes "Other".
 */
final class AssetImporter
{
    /**
     * The layouts the importer knows; the CSV's tab picks one.
     *
     * @var list<class-string<TabProfile>>
     */
    private const array Profiles = [
        CityTabProfile::class, CommunicationProfile::class, CamerasProfile::class,
        StudyZoneLaptopsProfile::class, ExtraLaptopsProfile::class,
    ];

    /** Tabs of the sheet that are never imported, with the reason. */
    private const array Refused = ['GMAILS' => 'it holds account credentials'];

    /** Fields whose unknown words the report lists, to extend ValueMap. */
    private const array VocabularyFields = ['status', 'category', 'condition', 'city', 'center', 'program'];

    public function __construct(
        private readonly AssetRowReader $rows,
        private readonly AssetRowWriter $writer,
        private readonly CityResolver $cities,
        private readonly ValueMap $values,
        private readonly AssetAccess $access,
    ) {}

    /**
     * The profile that reads a tab and the tab's name as it spells it.
     *
     * @return array{0: TabProfile, 1: string}|null
     */
    public static function profileFor(string $tab): ?array
    {
        foreach (self::Profiles as $class) {
            $profile = new $class;
            $name = $profile->tabName($tab);

            if ($name !== null) {
                return [$profile, $name];
            }
        }

        return null;
    }

    /**
     * Every tab a profile reads; with $cityTabs false, only the tabs that are
     * not city tabs.
     *
     * @return list<string>
     */
    public static function tabNames(bool $cityTabs = true): array
    {
        $names = [];

        foreach (self::Profiles as $class) {
            $profile = new $class;

            if ($cityTabs || ! $profile->isCityTab()) {
                $names = [...$names, ...$profile->tabs()];
            }
        }

        return $names;
    }

    /**
     * @throws RuntimeException when the tab is refused or has no profile, an
     *                          account may not do what the run needs, the file cannot be read or
     *                          lacks a required column, or the tab's city is not in the hub
     */
    public function run(string $tab, string $path, User $actor, bool $dryRun, ?User $approver = null): AssetImportReport
    {
        foreach (self::Refused as $name => $why) {
            if (TabProfile::key($name) === TabProfile::key($tab)) {
                throw new RuntimeException("No import profile for tab \"{$name}\": {$why}, and it is never imported.");
            }
        }

        [$profile, $source] = self::profileFor($tab) ?? throw new RuntimeException(
            "No import profile for tab \"{$tab}\". Tabs with a profile: ".implode(', ', self::tabNames()).'.',
        );

        if (! $actor->can('inventory.import')) {
            throw new RuntimeException("The account {$actor->email} does not hold inventory.import.");
        }

        if ($approver !== null && $approver->is($actor)) {
            throw new RuntimeException('The --approver account must differ from --as: nobody decides a disposal they requested.');
        }

        $reader = CsvReader::open($path, $profile->keep(), $profile->drop());
        $match = $profile->match($reader->headers());

        if ($match['missing'] !== []) {
            throw new RuntimeException('The file has no column for: '.implode(', ', $match['missing']).'. Headers found: '.implode(', ', $reader->headers()).'.');
        }

        $cityId = null;

        if ($profile->isCityTab()) {
            $cityId = $this->cities->resolve($this->values->cityName($source))
                ?? throw new RuntimeException("No city in the hub matches the tab \"{$source}\".");
        }

        $this->checkAccess($actor, $approver, ($cityId === null ? $this->rowCities($reader, $match['fields']) : [$cityId => $source])
            + $this->centerCities($reader, $match['fields']));

        $this->rows->load($profile, $source, $cityId);
        $c = new AssetImportTally;
        $this->headerProblems($reader, $match, $c);
        $run = new AssetImportRun($profile, $source, $actor, $approver, self::tabNames());

        $previous = Auth::user();
        Auth::setUser($actor);

        try {
            Activity::withoutRecording(fn () => $this->importRows($reader, $match['fields'], $run, $c, $dryRun));
        } finally {
            $previous === null ? Auth::forgetUser() : Auth::setUser($previous);
        }

        return new AssetImportReport(
            dryRun: $dryRun,
            tab: $source,
            rowsRead: $c->read,
            created: $c->created,
            updated: $c->updated,
            skipped: $c->skipped,
            needsReview: $c->review,
            deferred: $c->deferred,
            unmatchedHolders: $c->unmatchedHolders,
            historyAdded: $c->history,
            pastUnmatched: $c->pastUnmatched,
            pendingSales: $c->pendingSales,
            simLines: $c->simLines,
            createdByStatus: $c->byStatus,
            custodies: $c->custodies,
            disposed: $c->disposed,
            problems: $c->problems,
            unmapped: $c->unmapped,
            droppedHeaders: $reader->dropped(),
            emptyHeaders: $reader->droppedEmpty(),
            unknownHeaders: $match['unknown'],
        );
    }

    /**
     * @param  array<string, string>  $fields  header as written => canonical field
     */
    private function importRows(CsvReader $reader, array $fields, AssetImportRun $run, AssetImportTally $c, bool $dryRun): void
    {
        $headers = array_flip($fields);
        $column = fn (string $field): string => $headers[$field] ?? '';
        $seen = [];

        DB::beginTransaction();

        try {
            foreach ($reader->rows() as $number => $cells) {
                $c->read++;
                $byField = [];

                foreach ($fields as $header => $field) {
                    $byField[$field] = $cells[$header] ?? '';
                }

                $row = $this->rows->read($byField);

                if ($row->serial !== null && isset($seen[$row->serial])) {
                    $this->review($c, $number, [['field' => 'serial', 'reason' => 'duplicate_serial']], $column);

                    continue;
                }

                if ($row->serial !== null) {
                    $seen[$row->serial] = true;
                }

                $this->importRow($row, $byField, $number, $run, $column, $c);
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    /**
     * @param  array<string, string>  $cells  canonical field => text
     * @param  callable(string): string  $column
     */
    private function importRow(AssetRow $row, array $cells, int $number, AssetImportRun $run, callable $column, AssetImportTally $c): void
    {
        $asset = $row->serial !== null
            ? Asset::withTrashed()->where('serial_number', $row->serial)->first()
            : Asset::withTrashed()->where('legacy_source', $run->source)->where('legacy_row', $number)->first();

        if (in_array(['field' => 'category', 'reason' => 'sim_line'], $row->review, true)) {
            $c->simLines++;
            $c->problem($number, $column('category'), AssetImportReport::Reasons['sim_line']);

            return;
        }

        if ($row->deferred) {
            $this->dispose($asset, $row, $cells, $number, $run, $column, $c);

            return;
        }

        if ($asset !== null && ($asset->trashed() || $asset->legacy_source === $run->source)) {
            $c->skipped++;

            return;
        }

        if ($row->needsReview()) {
            $this->review($c, $number, $row->review, $column);
            $this->countUnmapped($row, $cells, $column, $c);

            return;
        }

        if ($asset === null) {
            if ($this->legacyRowTaken($row, $number, $run)) {
                $this->review($c, $number, [['field' => 'serial', 'reason' => 'row_taken']], $column);

                return;
            }

            $this->attempt($number, $c, function () use ($row, $number, $run, $column, $c): void {
                $result = $this->writer->create($row, $number, $run);
                $c->created++;
                $c->byStatus[$result['status']->value] = ($c->byStatus[$result['status']->value] ?? 0) + 1;
                $this->countWrite($row, $result, $number, $column, $c);
            });

            return;
        }

        if (! $run->profile->isCityTab()) {
            $this->enrich($asset, $row, $number, $run, $column, $c);

            return;
        }

        if (! in_array($asset->legacy_source, self::tabNames(cityTabs: false), true)) {
            $this->review($c, $number, [['field' => 'serial', 'reason' => 'serial_in_other_city']], $column);

            return;
        }

        $this->claim($asset, $row, $number, $run, $column, $c);
    }

    /**
     * A city tab row for an asset another tab placed.
     *
     * @param  callable(string): string  $column
     */
    private function claim(Asset $asset, AssetRow $row, int $number, AssetImportRun $run, callable $column, AssetImportTally $c): void
    {
        $problem = match (true) {
            $asset->city_id !== $row->cityId() => ['field' => 'city', 'reason' => 'placed_elsewhere'],
            $asset->center_id !== $row->centerId() => ['field' => 'center', 'reason' => 'placed_elsewhere'],
            ! $this->untouched($asset) => ['field' => 'status', 'reason' => 'asset_changed'],
            $this->legacyRowTaken($row, $number, $run) => ['field' => 'serial', 'reason' => 'row_taken'],
            default => null,
        };

        if ($problem !== null) {
            $this->review($c, $number, [$problem], $column);

            return;
        }

        $this->attempt($number, $c, function () use ($asset, $row, $number, $run, $column, $c): void {
            $result = $this->writer->claim($asset, $row, $number, $run);
            $c->updated++;
            $this->countWrite($row, $result, $number, $column, $c);
        });
    }

    /**
     * Another tab's row for an asset that is already registered.
     *
     * @param  callable(string): string  $column
     */
    private function enrich(Asset $asset, AssetRow $row, int $number, AssetImportRun $run, callable $column, AssetImportTally $c): void
    {
        $this->attempt($number, $c, function () use ($asset, $row, $number, $run, $column, $c): void {
            $result = $this->writer->enrich($asset, $row, $run);
            $result['changed'] ? $c->updated++ : $c->skipped++;
            $c->history += $result['history'];
            $notices = $row->notices;

            if ($asset->city_id !== $row->cityId()) {
                $notices[] = ['field' => 'city', 'reason' => 'location_differs'];
            } elseif ($row->centerId() !== null && $asset->center_id !== $row->centerId()) {
                $notices[] = ['field' => 'center', 'reason' => 'location_differs'];
            }

            if ($result['changed'] && $row->pastUnmatched > 0) {
                $c->pastUnmatched += $row->pastUnmatched;
                $notices[] = ['field' => $column('old_users') === '' ? 'holder' : 'old_users', 'reason' => 'past_unmatched'];
            }

            foreach ($notices as $notice) {
                $c->problem($number, $column($notice['field']), AssetImportReport::Reasons[$notice['reason']]);
            }
        });
    }

    /**
     * A sold or disposed row: an approved disposal with an approver, else
     * deferred; a sale without its record waits as a pending sale record.
     *
     * @param  array<string, string>  $cells
     * @param  callable(string): string  $column
     */
    private function dispose(?Asset $asset, AssetRow $row, array $cells, int $number, AssetImportRun $run, callable $column, AssetImportTally $c): void
    {
        if ($asset !== null && ($asset->trashed() || in_array($asset->status, [AssetStatus::Sold, AssetStatus::Disposed], true)
            || $asset->disposals()->where('status', DisposalStatus::Approved->value)->exists())) {
            $c->skipped++;

            return;
        }

        if ($run->approver === null) {
            $c->deferred++;
            $c->problem($number, $column('status'), AssetImportReport::Reasons['deferred']);

            return;
        }

        if ($row->saleMissing !== null) {
            $c->pendingSales++;
            $c->problem($number, $column($row->saleMissing) === '' ? $column('status') : $column($row->saleMissing), AssetImportReport::Reasons['pending_sale']);

            return;
        }

        if ($row->needsReview() || ($asset === null && $this->legacyRowTaken($row, $number, $run))) {
            $this->review($c, $number, $row->needsReview() ? $row->review : [['field' => 'serial', 'reason' => 'row_taken']], $column);
            $this->countUnmapped($row, $cells, $column, $c);

            return;
        }

        $this->attempt($number, $c, function () use ($asset, $row, $number, $run, $c): void {
            $type = $row->disposal ?? DisposalType::Disposed;

            if ($this->writer->dispose($asset, $row, $number, $run)) {
                $status = $type === DisposalType::Sold ? AssetStatus::Sold : AssetStatus::Disposed;
                $c->created++;
                $c->byStatus[$status->value] = ($c->byStatus[$status->value] ?? 0) + 1;
            }

            $c->disposed[$type->value] = ($c->disposed[$type->value] ?? 0) + 1;
        });
    }

    /**
     * Run a row's write; a refusal by the register or a gate makes the row a
     * review row (its savepoint is already rolled back).
     *
     * @param  callable(): void  $write
     */
    private function attempt(int $number, AssetImportTally $c, callable $write): void
    {
        try {
            $write();
        } catch (InvalidAssetState $e) {
            $c->review++;
            $c->problem($number, '', AssetImportReport::Reasons['refused'].' ('.$e->getMessage().')');
        } catch (AuthorizationException) {
            $c->review++;
            $c->problem($number, '', AssetImportReport::Reasons['not_authorised']);
        }
    }

    /**
     * Count a created or taken-over row: its custody, unmatched holder, past
     * holders and notices.
     *
     * @param  array{status: AssetStatus, withHolder: bool, history: int}  $result
     * @param  callable(string): string  $column
     */
    private function countWrite(AssetRow $row, array $result, int $number, callable $column, AssetImportTally $c): void
    {
        $notices = $row->notices;

        if ($result['withHolder'] && $row->holderType !== null) {
            $c->custodies[$row->holderType->value] = ($c->custodies[$row->holderType->value] ?? 0) + 1;
        }

        if (! $result['withHolder'] && $row->holderType !== null) {
            $notices[] = ['field' => 'holder', 'reason' => 'holder_refused'];
        }

        if ($row->unmatchedHolder || (! $result['withHolder'] && $row->holderType !== null)) {
            $c->unmatchedHolders++;
        }

        $c->history += $result['history'];

        if ($row->pastUnmatched > 0) {
            $c->pastUnmatched += $row->pastUnmatched;
            $notices[] = ['field' => $column('old_users') === '' ? 'holder' : 'old_users', 'reason' => 'past_unmatched'];
        }

        foreach ($notices as $notice) {
            $c->problem($number, $column($notice['field']), AssetImportReport::Reasons[$notice['reason']]);
        }
    }

    /**
     * Whether nobody has handed over, transferred, or asked to dispose of an
     * asset since another tab placed it.
     */
    private function untouched(Asset $asset): bool
    {
        return in_array($asset->status, [AssetStatus::InStock, AssetStatus::Broken, AssetStatus::Missing], true)
            && ! $asset->custodies()->open()->exists()
            && ! $asset->disposals()->exists()
            && ! $asset->transferItems()->exists();
    }

    /**
     * Whether another asset already came from this tab's row (a serial row
     * whose serial changed since).
     */
    private function legacyRowTaken(AssetRow $row, int $number, AssetImportRun $run): bool
    {
        return $row->serial !== null
            && Asset::withTrashed()->where('legacy_source', $run->source)->where('legacy_row', $number)->exists();
    }

    /**
     * The other cities the Center column sends rows to ("Micro Projects
     * AlWadi" → Homs Rural), checked up front like the file's own cities.
     *
     * @param  array<string, string>  $fields  header as written => canonical field
     * @return array<int, string> city id => city name as the value map writes it
     */
    private function centerCities(CsvReader $reader, array $fields): array
    {
        $header = array_search('center', $fields, true);
        $cities = [];

        if ($header === false) {
            return [];
        }

        foreach ($reader->rows() as $cells) {
            $place = $this->values->centerElsewhere($cells[$header] ?? '');
            $id = $place === null ? null : $this->cities->resolve($place['city']);

            if ($id !== null) {
                $cities[$id] ??= $place['city'];
            }
        }

        return $cities;
    }

    /**
     * The cities the rows of a tab without its own city name, as id => the
     * sheet's spelling (unknown ones are left to the rows' review).
     *
     * @param  array<string, string>  $fields
     * @return array<int, string>
     */
    private function rowCities(CsvReader $reader, array $fields): array
    {
        $header = array_search('city', $fields, true);
        $cities = [];

        if ($header === false) {
            return [];
        }

        foreach ($reader->rows() as $cells) {
            $cell = $cells[$header] ?? '';
            $id = $cell === '' ? null : $this->cities->resolve($this->values->cityName($cell));

            if ($id !== null) {
                $cities[$id] ??= $cell;
            }
        }

        return $cities;
    }

    /**
     * The run's account must manage and assign (and, with an approver,
     * request disposals) in every city; the approver must approve them there.
     *
     * @param  array<int, string>  $cities  city id => name
     */
    private function checkAccess(User $actor, ?User $approver, array $cities): void
    {
        $permissions = ['inventory.manage', 'inventory.assign', ...($approver === null ? [] : ['inventory.dispose'])];

        foreach ($cities as $cityId => $city) {
            foreach ($permissions as $permission) {
                if (! $this->access->allows($actor, $permission, $cityId)) {
                    throw new RuntimeException("The account {$actor->email} does not hold {$permission} in {$city}.");
                }
            }

            if ($approver !== null && ! $this->access->allows($approver, 'inventory.approve-disposal', $cityId)) {
                throw new RuntimeException("The approver {$approver->email} does not hold inventory.approve-disposal in {$city}.");
            }
        }
    }

    /**
     * @param  list<array{field: string, reason: string}>  $problems
     * @param  callable(string): string  $column
     */
    private function review(AssetImportTally $c, int $number, array $problems, callable $column): void
    {
        $c->review++;

        foreach ($problems as $problem) {
            $c->problem($number, $column($problem['field']), AssetImportReport::Reasons[$problem['reason']]);
        }
    }

    /**
     * Count the words of a review row's vocabulary columns that no map knows.
     *
     * @param  array<string, string>  $cells
     * @param  callable(string): string  $column
     */
    private function countUnmapped(AssetRow $row, array $cells, callable $column, AssetImportTally $c): void
    {
        foreach ($row->review as $problem) {
            $field = $problem['field'];
            $word = $cells[$field] ?? '';

            if ($word !== '' && in_array($field, self::VocabularyFields, true)) {
                $c->unmapped[$column($field)][$word] = ($c->unmapped[$column($field)][$word] ?? 0) + 1;
            }
        }
    }

    /**
     * Header-level problems, reported on row 1 (the sheet's header row).
     *
     * @param  array{fields: array<string, string>, repeated: list<string>, unknown: list<string>, missing: list<string>}  $match
     */
    private function headerProblems(CsvReader $reader, array $match, AssetImportTally $c): void
    {
        foreach ($reader->dropped() as $header) {
            $c->problem(1, $header, AssetImportReport::Reasons['credential_column']);
        }

        foreach ($match['repeated'] as $header) {
            $c->problem(1, $header, AssetImportReport::Reasons['repeated_column']);
        }

        foreach ($match['unknown'] as $header) {
            $c->problem(1, $header, AssetImportReport::Reasons['unknown_column']);
        }
    }
}
