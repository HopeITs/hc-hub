<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\Center;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;

/**
 * What the asset page's custody dialogs offer (I07): the holders an actor may
 * hand an asset to, and the statuses they may report it in. The same limits
 * AssignAsset and ReportAssetCondition check again on the server: active
 * employees and centers of the asset's city (every city with
 * `inventory.view-all`), any department; Broken / Missing for whoever may
 * report, "back in service" or "found" only with `assign`.
 */
final class CustodyOptions
{
    /**
     * The most employees one search returns.
     */
    public const int SearchLimit = 20;

    /**
     * The holder types an asset can be handed to (the store is reached by
     * returning it).
     *
     * @var list<HolderType>
     */
    public const array HolderTypes = [HolderType::Employee, HolderType::Center, HolderType::Department];

    /**
     * Active employees $actor may hand $asset to.
     *
     * @return Builder<Employee>
     */
    public static function employees(Asset $asset, User $actor): Builder
    {
        return Employee::query()
            ->active()
            ->forCity($actor->can('inventory.view-all') ? null : $asset->city_id);
    }

    /**
     * The first SearchLimit of those employees whose name matches $term,
     * name columns only: id => name. Nothing for a blank term.
     *
     * @return array<int, string>
     */
    public static function searchEmployees(Asset $asset, User $actor, string $term): array
    {
        if (trim($term) === '') {
            return [];
        }

        return self::employees($asset, $actor)
            ->whereNameLike($term)
            ->orderBy('first_name_en')
            ->orderBy('last_name_en')
            ->orderBy('id')
            ->limit(self::SearchLimit)
            ->get(Employee::NameColumns)
            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->name])
            ->all();
    }

    /**
     * The name of one employee $actor may hand $asset to, null otherwise.
     */
    public static function employeeName(Asset $asset, User $actor, int $employeeId): ?string
    {
        return self::employees($asset, $actor)->whereKey($employeeId)->first(Employee::NameColumns)?->name;
    }

    /**
     * Active centers $actor may hand $asset to: id => name.
     *
     * @return array<int, string>
     */
    public static function centers(Asset $asset, User $actor): array
    {
        return Center::options($actor->can('inventory.view-all') ? null : $asset->city_id);
    }

    /**
     * Every department: id => name.
     *
     * @return array<int, string>
     */
    public static function departments(): array
    {
        return Department::options()
            ->mapWithKeys(fn (Department $department): array => [$department->id => trim((string) $department->name)])
            ->all();
    }

    /**
     * Whether $holderId is a holder of $type that $actor may hand $asset to.
     */
    public static function offersHolder(Asset $asset, User $actor, HolderType $type, int $holderId): bool
    {
        return match ($type) {
            HolderType::Employee => self::employees($asset, $actor)->whereKey($holderId)->exists(),
            HolderType::Center => array_key_exists($holderId, self::centers($asset, $actor)),
            HolderType::Department => array_key_exists($holderId, self::departments()),
            HolderType::Store => false,
        };
    }

    /**
     * The statuses $actor may report $asset in from where it stands: none
     * without `report`, and "back in service" / "found" (InStock) only with
     * `assign`, as ReportAssetCondition demands.
     *
     * @return list<AssetStatus>
     */
    public static function reportTargets(Asset $asset, User $actor): array
    {
        if (! $actor->can('report', $asset)) {
            return [];
        }

        $targets = self::problemTargets($asset->status);

        if (ReportAssetCondition::isAllowed($asset->status, AssetStatus::InStock) && $actor->can('assign', $asset)) {
            $targets[] = AssetStatus::InStock;
        }

        return $targets;
    }

    /**
     * The problems that can be reported on an asset in $from: broken or
     * missing. This is all a holder may report on their own item ("My
     * equipment"); putting an asset back in service needs `assign`.
     *
     * @return list<AssetStatus>
     */
    public static function problemTargets(AssetStatus $from): array
    {
        return array_values(array_filter(
            [AssetStatus::Broken, AssetStatus::Missing],
            fn (AssetStatus $to): bool => ReportAssetCondition::isAllowed($from, $to),
        ));
    }

    /**
     * What a report target is called: the status, or for InStock the move
     * back ("back in service" from Broken, "found" from Missing).
     */
    public static function targetLabel(AssetStatus $from, AssetStatus $to): string
    {
        if ($to !== AssetStatus::InStock) {
            return $to->label();
        }

        return __($from === AssetStatus::Missing ? 'inventory.custody.menu.found' : 'inventory.custody.menu.back_in_service');
    }
}
