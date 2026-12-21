<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use App\Models\Activity;
use App\Support\ArabicText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\EmployeeItem;
use Modules\Inventory\Actions\Assets\CreateAsset;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Support\AssetAccess;
use RuntimeException;
use Throwable;

/**
 * Brings HR's old personal-item list (`employee_items`) in as assets with an
 * open custody on the employee (I11). Callable without the console; HR is only
 * read.
 *
 * Each row matches an asset by serial (same normalisation as the sheet import)
 * or, without a serial, by its own legacy key (`legacy_source` =
 * `employee_items`, `legacy_row` = the row id); otherwise a new asset is
 * created through CreateAsset in the employee's city. The custody opens through
 * AssignAsset, dated by the row's `created_at` (the only date the table has).
 * Writes go through the Actions as the given account; activity recording is off.
 * One transaction holds the run (a dry run rolls it back), each row has its own
 * savepoint. Idempotent: once the employee holds the asset, a row changes
 * nothing. An asset held by someone else or not in stock is left as it is and
 * reported. A word the value map does not know, a missing employee or an
 * employee without a city makes the row a review row: nothing is written.
 */
final class EmployeeItemsMigrator
{
    public const string Source = 'employee_items';

    /** @var array<string, int>|null folded slug or name => category id */
    private ?array $categories = null;

    public function __construct(
        private readonly ValueMap $values,
        private readonly AssetAccess $access,
        private readonly CreateAsset $createAsset,
        private readonly AssignAsset $assignAsset,
        private readonly ReportAssetCondition $reportCondition,
    ) {}

    /**
     * @throws RuntimeException when the account may not do what the run needs
     */
    public function run(User $actor, bool $dryRun): AssetImportReport
    {
        if (! $actor->can('inventory.import')) {
            throw new RuntimeException("The account {$actor->email} does not hold inventory.import.");
        }

        $this->checkAccess($actor);
        $this->categories = null;
        $c = new AssetImportTally;
        $matched = 0;

        $previous = Auth::user();
        Auth::setUser($actor);

        try {
            Activity::withoutRecording(function () use ($dryRun, $c, &$matched): void {
                DB::beginTransaction();

                try {
                    foreach (EmployeeItem::query()->orderBy('id')->lazyById(200) as $item) {
                        $c->read++;
                        $matched += $this->migrate($item, $c);
                    }

                    $dryRun ? DB::rollBack() : DB::commit();
                } catch (Throwable $e) {
                    DB::rollBack();

                    throw $e;
                }
            });
        } finally {
            $previous === null ? Auth::forgetUser() : Auth::setUser($previous);
        }

        return new AssetImportReport(
            dryRun: $dryRun,
            tab: self::Source,
            rowsRead: $c->read,
            created: $c->created,
            updated: 0,
            skipped: $c->skipped,
            needsReview: $c->review,
            deferred: 0,
            unmatchedHolders: 0,
            historyAdded: 0,
            pastUnmatched: 0,
            pendingSales: 0,
            simLines: 0,
            createdByStatus: $c->byStatus,
            custodies: $c->custodies,
            disposed: [],
            problems: $c->problems,
            unmapped: $c->unmapped,
            droppedHeaders: [],
            emptyHeaders: 0,
            unknownHeaders: [],
            matched: $matched,
        );
    }

    /**
     * One row; returns 1 when it matched an existing asset.
     */
    private function migrate(EmployeeItem $item, AssetImportTally $c): int
    {
        $serial = Asset::normalizeSerial($item->serial_number);
        $asset = $serial !== null
            ? Asset::withTrashed()->where('serial_number', $serial)->first()
            : Asset::withTrashed()->where('legacy_source', self::Source)->where('legacy_row', $item->id)->first();

        $employee = Employee::query()->find($item->employee_id, ['id', 'city_id']);

        if ($employee === null) {
            $this->review($c, $item->id, 'employee_id', 'employee_missing');

            return 0;
        }

        if ($asset !== null) {
            $this->matchedRow($asset, $employee, $item, $c);

            return 1;
        }

        $this->newRow($item, $employee, $serial, $c);

        return 0;
    }

    private function matchedRow(Asset $asset, Employee $employee, EmployeeItem $item, AssetImportTally $c): void
    {
        $open = $asset->custodies()->open()->first();

        if ($open !== null && $open->holder_type === HolderType::Employee && $open->employee_id === $employee->id) {
            $c->skipped++;

            return;
        }

        if ($open !== null) {
            $this->skip($c, $item->id, 'serial_number', 'held_by_other');

            return;
        }

        if ($asset->trashed() || $asset->status !== AssetStatus::InStock) {
            $this->skip($c, $item->id, 'serial_number', 'not_in_stock');

            return;
        }

        try {
            DB::transaction(fn () => $this->assign($asset, $employee, $item));
            $this->countCustody($c);
        } catch (InvalidAssetState) {
            $this->skip($c, $item->id, 'employee_id', 'assign_refused');
        } catch (AuthorizationException) {
            $this->skip($c, $item->id, 'employee_id', 'not_authorised');
        }
    }

    private function newRow(EmployeeItem $item, Employee $employee, ?string $serial, AssetImportTally $c): void
    {
        $review = [];
        $categoryId = $this->category((string) $item->item);

        if (trim((string) $item->item) === '') {
            $review[] = ['item', 'category_empty'];
        } elseif ($categoryId === null) {
            $review[] = ['item', 'unknown_category'];
            $c->unmapped['item'][trim((string) $item->item)] = ($c->unmapped['item'][trim((string) $item->item)] ?? 0) + 1;
        }

        $status = trim((string) $item->status) === '' ? AssetStatus::InUse : $this->values->assetStatus((string) $item->status);

        if ($status === null) {
            $review[] = ['status', 'unknown_status'];
            $c->unmapped['status'][trim((string) $item->status)] = ($c->unmapped['status'][trim((string) $item->status)] ?? 0) + 1;
        } elseif ($status->isTerminal()) {
            $review[] = ['status', 'item_terminal'];
        }

        if ($employee->city_id === null) {
            $review[] = ['employee_id', 'employee_no_city'];
        }

        if ($review !== []) {
            $c->review++;

            foreach ($review as [$column, $reason]) {
                $c->problem($item->id, $column, AssetImportReport::Reasons[$reason]);
            }

            return;
        }

        try {
            DB::transaction(function () use ($item, $employee, $serial, $categoryId, $status): void {
                $asset = $this->createAsset->handle([
                    'category_id' => $categoryId,
                    'brand' => $this->text($item->brand),
                    'model' => $this->text($item->model),
                    'serial_number' => $serial,
                    'condition' => $status === AssetStatus::Broken ? AssetCondition::Poor : AssetCondition::Good,
                    'city_id' => $employee->city_id,
                    'notes' => $this->text($item->notes),
                    'legacy_source' => self::Source,
                    'legacy_row' => $item->id,
                ]);

                $this->assign($asset, $employee, $item);

                if ($status === AssetStatus::Broken || $status === AssetStatus::Missing) {
                    $this->reportCondition->handle($asset, $status, null);
                }
            });
        } catch (InvalidAssetState $e) {
            $c->review++;
            $c->problem($item->id, '', AssetImportReport::Reasons['refused'].' ('.$e->getMessage().')');

            return;
        } catch (AuthorizationException) {
            $c->review++;
            $c->problem($item->id, '', AssetImportReport::Reasons['not_authorised']);

            return;
        }

        $c->created++;
        $c->byStatus[$status->value] = ($c->byStatus[$status->value] ?? 0) + 1;
        $this->countCustody($c);
    }

    private function assign(Asset $asset, Employee $employee, EmployeeItem $item): void
    {
        $this->assignAsset->handle($asset, HolderType::Employee, $employee->id, $asset->condition, handedAt: $item->created_at, confirmed: true);
    }

    private function countCustody(AssetImportTally $c): void
    {
        $c->custodies[HolderType::Employee->value] = ($c->custodies[HolderType::Employee->value] ?? 0) + 1;
    }

    private function review(AssetImportTally $c, int $row, string $column, string $reason): void
    {
        $c->review++;
        $c->problem($row, $column, AssetImportReport::Reasons[$reason]);
    }

    private function skip(AssetImportTally $c, int $row, string $column, string $reason): void
    {
        $c->skipped++;
        $c->problem($row, $column, AssetImportReport::Reasons[$reason]);
    }

    private function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function category(string $word): ?int
    {
        if ($this->categories === null) {
            $this->categories = [];

            foreach (Category::query()->where('is_active', true)->orderBy('id')->get(['id', 'slug', 'name_en', 'name_ar']) as $category) {
                foreach ([$category->slug, $category->name_en, $category->name_ar] as $label) {
                    $this->categories[$this->key((string) $label)] ??= $category->id;
                }
            }
        }

        $word = trim($word);

        return $word === '' ? null : $this->categories[$this->key($this->values->categorySlug($word) ?? $word)] ?? null;
    }

    private function key(string $label): string
    {
        return ArabicText::fold(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }

    /**
     * The run's account must manage and assign in every city its employees
     * live in. A city nobody resolves is left to the rows' review.
     */
    private function checkAccess(User $actor): void
    {
        $cityIds = Employee::query()->whereIn('id', EmployeeItem::query()->select('employee_id'))
            ->whereNotNull('city_id')->distinct()->pluck('city_id');

        foreach ($cityIds as $cityId) {
            foreach (['inventory.manage', 'inventory.assign'] as $permission) {
                if (! $this->access->allows($actor, $permission, (int) $cityId)) {
                    throw new RuntimeException("The account {$actor->email} does not hold {$permission} in city #{$cityId}.");
                }
            }
        }
    }
}
