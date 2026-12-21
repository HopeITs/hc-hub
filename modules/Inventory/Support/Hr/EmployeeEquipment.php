<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Hr;

use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\AssetAccess;

/**
 * What an employee's custody looks like to a reader (I09 slice 2): the single
 * source for the "Asset custody" tab on the profile, the handover / clearance
 * form and the offboarding step.
 *
 * Who may read an employee's custody: the employee themself, anyone with
 * `inventory.view-all`, or anyone holding `inventory.view-city` in the
 * employee's city. What they read: the employee reads everything they hold
 * or held; any other reader only the assets inside `Asset::visibleTo()`, so a
 * city-scoped viewer never reads an asset of another city. Price, invoice and
 * supplier are never selected for display.
 */
final class EmployeeEquipment
{
    /** The most returned custodies one reader gets (as on "My equipment"). */
    public const int HistoryLimit = 50;

    /**
     * The asset columns a reader gets: no price, invoice, supplier or notes.
     *
     * @var list<string>
     */
    private const array Columns = [
        'id', 'asset_tag', 'category_id', 'brand', 'model', 'serial_number', 'status', 'condition',
        'city_id', 'holder_type', 'employee_id',
    ];

    /** The most custodies one timeline reads. */
    public const int TimelineLimit = 200;

    public function __construct(private readonly AssetAccess $access) {}

    /**
     * Whether $viewer may read the custody of employee $employeeId. False for
     * an employee that does not exist. Constant queries.
     */
    public function canView(User $viewer, int $employeeId): bool
    {
        if ($viewer->employee_id !== null && (int) $viewer->employee_id === $employeeId) {
            return true;
        }

        $employee = Employee::query()->whereKey($employeeId)->first(['id', 'city_id']);

        if ($employee === null) {
            return false;
        }

        if ($viewer->can('inventory.view-all')) {
            return true;
        }

        return $employee->city_id !== null && $this->access->allows($viewer, 'inventory.view-city', (int) $employee->city_id);
    }

    /**
     * What the employee holds now, by tag: the assets whose holder is the
     * employee (an imported asset with no custody row is among them).
     *
     * @return Collection<int, Asset>
     */
    public function current(User $viewer, int $employeeId): Collection
    {
        return Asset::query()
            ->heldBy($employeeId)
            ->when(! $this->isSelf($viewer, $employeeId), fn ($query) => $query->visibleTo($viewer))
            ->select(array_map(fn (string $column): string => 'inventory_assets.'.$column, self::Columns))
            ->with(['category', 'openCustody'])
            ->orderBy('asset_tag')
            ->get();
    }

    /**
     * Closed custodies, newest first, capped; the asset may be disposed since.
     *
     * @return Collection<int, Custody>
     */
    public function returned(User $viewer, int $employeeId): Collection
    {
        return Custody::query()
            ->where('employee_id', $employeeId)
            ->whereNotNull('returned_at')
            ->when(! $this->isSelf($viewer, $employeeId), fn ($query) => $query->whereHas('asset', fn ($asset) => $asset->withTrashed()->visibleTo($viewer)))
            ->with(['asset' => fn ($asset) => $asset->withTrashed()->select(self::Columns)->with('category')])
            ->latest('returned_at')
            ->latest('id')
            ->limit(self::HistoryLimit)
            ->get();
    }

    /**
     * Every custody of the employee, open and closed, newest hand-over first,
     * for the employee's timeline (capped). The employee reads all of theirs;
     * any other reader only the custodies of assets inside `Asset::visibleTo()`.
     * With $withoutChecklist, custodies that came from an HR checklist line
     * are left out (Hr lists those itself). The assets carry no price, invoice
     * or supplier, and may be soft-deleted since (`deleted_at` is read).
     *
     * @return Collection<int, Custody>
     */
    public function custodies(User $viewer, int $employeeId, bool $withoutChecklist = false): Collection
    {
        return Custody::query()
            ->where('employee_id', $employeeId)
            ->when($withoutChecklist, fn ($query) => $query->whereNull('checklist_id'))
            ->when(! $this->isSelf($viewer, $employeeId), fn ($query) => $query->whereHas('asset', fn ($asset) => $asset->withTrashed()->visibleTo($viewer)))
            ->with(['asset' => fn ($asset) => $asset->withTrashed()->select([...self::Columns, 'deleted_at'])->with('category')])
            ->latest('handed_at')
            ->latest('id')
            ->limit(self::TimelineLimit)
            ->get();
    }

    /**
     * Everything the employee still holds in the register, whoever asks (HR
     * must know what to chase), as tag and a short label: category, brand and
     * model. No serial, no price.
     *
     * @return list<array{tag: string, label: string}>
     */
    public function stillHeld(int $employeeId): array
    {
        $assets = Asset::query()
            ->heldBy($employeeId)
            ->with('category:id,name_en,name_ar')
            ->orderBy('asset_tag')
            ->get(['id', 'asset_tag', 'category_id', 'brand', 'model']);

        return array_values($assets->map(fn (Asset $asset): array => [
            'tag' => $asset->asset_tag,
            'label' => collect([$asset->category?->name, trim($asset->brand.' '.$asset->model)])
                ->filter(fn (?string $part): bool => $part !== null && $part !== '')
                ->implode(' · '),
        ])->all());
    }

    private function isSelf(User $viewer, int $employeeId): bool
    {
        return $viewer->employee_id !== null && (int) $viewer->employee_id === $employeeId;
    }
}
