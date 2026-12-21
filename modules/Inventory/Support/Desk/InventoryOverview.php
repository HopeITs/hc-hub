<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Desk;

use Illuminate\Support\Collection;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\CategoryGroup;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\SimStatus;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Models\License;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Support\AssetAccess;
use stdClass;

/**
 * Everything the inventory overview page draws (I18), read through the scopes
 * the registers use (Asset::visibleTo and its siblings), so a number here is
 * the number the register it links to will list.
 *
 * Grouped queries only: the register by city and status and by category group
 * and status are one query each, the queues one count each, so the number of
 * queries depends on what the viewer may see, never on how many cities or
 * assets there are. Retired assets (sold, disposed) are not counted. A queue
 * the viewer has no right to act on is null, not zero.
 *
 * @phpstan-type Counts array{in_use: int, in_stock: int, broken: int, missing: int}
 */
final class InventoryOverview
{
    /** Days ahead the "licences ending" queue looks, as the licence register's "soon" filter does. */
    public const int LicenseDays = 30;

    public function __construct(
        private readonly AssetAccess $access,
        private readonly InventoryQueues $queues,
    ) {}

    /**
     * The four statuses the overview shows.
     *
     * @return list<AssetStatus>
     */
    public static function statuses(): array
    {
        return [AssetStatus::InUse, AssetStatus::InStock, AssetStatus::Broken, AssetStatus::Missing];
    }

    /**
     * @return array{statuses: Counts, cities: list<array{id: int, name: string, counts: Counts, total: int}>, groups: list<array{group: string, label: string, counts: Counts, total: int}>, queues: array{handovers: int, transfers: int|null, disposals: int|null, licenses: int|null, sims: int|null}}
     */
    public function for(User $user): array
    {
        $byCity = $this->groupedByCity($user);
        $byGroup = $this->groupedByCategoryGroup($user);

        $totals = $this->blank();

        foreach ($byCity as $counts) {
            foreach (array_keys($totals) as $status) {
                $totals[$status] += $counts[$status];
            }
        }

        return [
            'statuses' => $totals,
            'cities' => $this->cityRows($byCity),
            'groups' => $this->groupRows($byGroup),
            'queues' => $this->queueCounts($user),
        ];
    }

    /**
     * Counts by city and status, in the user's scope.
     *
     * @return array<int|string, Counts>
     */
    private function groupedByCity(User $user): array
    {
        $rows = Asset::query()->visibleTo($user)
            ->toBase()
            ->whereIn('inventory_assets.status', $this->statusValues())
            ->selectRaw('inventory_assets.city_id as bucket, inventory_assets.status as status, count(*) as total')
            ->groupBy('inventory_assets.city_id', 'inventory_assets.status')
            ->get();

        return $this->fold($rows);
    }

    /**
     * Counts by category group and status, in the user's scope.
     *
     * @return array<int|string, Counts>
     */
    private function groupedByCategoryGroup(User $user): array
    {
        $rows = Asset::query()->visibleTo($user)
            ->toBase()
            ->join('inventory_categories', 'inventory_categories.id', '=', 'inventory_assets.category_id')
            ->whereIn('inventory_assets.status', $this->statusValues())
            ->selectRaw('inventory_categories.group as bucket, inventory_assets.status as status, count(*) as total')
            ->groupBy('inventory_categories.group', 'inventory_assets.status')
            ->get();

        return $this->fold($rows);
    }

    /**
     * One counts row per bucket, from rows of (bucket, status, total).
     *
     * @param  Collection<int, stdClass>  $rows
     * @return array<int|string, Counts>
     */
    private function fold(Collection $rows): array
    {
        $found = [];

        foreach ($rows as $row) {
            $found[$row->bucket][(string) $row->status] = (int) $row->total;
        }

        return array_map(fn (array $counts): array => [
            'in_use' => $counts['in_use'] ?? 0,
            'in_stock' => $counts['in_stock'] ?? 0,
            'broken' => $counts['broken'] ?? 0,
            'missing' => $counts['missing'] ?? 0,
        ], $found);
    }

    /**
     * @param  array<int|string, Counts>  $byCity
     * @return list<array{id: int, name: string, counts: Counts, total: int}>
     */
    private function cityRows(array $byCity): array
    {
        if ($byCity === []) {
            return [];
        }

        $rows = City::query()->whereIn('id', array_keys($byCity))->get(['id', 'name_en', 'name_ar'])
            ->map(fn (City $city): array => [
                'id' => (int) $city->id,
                'name' => $city->name,
                'counts' => $byCity[$city->id],
                'total' => array_sum($byCity[$city->id]),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return array_values($rows->all());
    }

    /**
     * @param  array<int|string, Counts>  $byGroup
     * @return list<array{group: string, label: string, counts: Counts, total: int}>
     */
    private function groupRows(array $byGroup): array
    {
        $rows = [];

        foreach (CategoryGroup::cases() as $group) {
            if (isset($byGroup[$group->value])) {
                $rows[] = ['group' => $group->value, 'label' => $group->label(), 'counts' => $byGroup[$group->value], 'total' => array_sum($byGroup[$group->value])];
            }
        }

        return $rows;
    }

    /**
     * @return array{handovers: int, transfers: int|null, disposals: int|null, licenses: int|null, sims: int|null}
     */
    private function queueCounts(User $user): array
    {
        $can = fn (string $permission): bool => $this->access->allowsSomewhere($user, $permission);

        return [
            'handovers' => $this->queues->visibleHandoverQuery($user)->count(),
            'transfers' => $can('inventory.transfer') ? $this->queues->incomingTransferQuery($user)->count() : null,
            'disposals' => $can('inventory.dispose') || $can('inventory.approve-disposal')
                ? Disposal::query()->visibleTo($user)->where('inventory_disposals.status', DisposalStatus::Pending->value)->count()
                : null,
            'licenses' => $can('inventory.licenses.manage') ? License::query()->visibleTo($user)->expiringWithin(self::LicenseDays)->count() : null,
            'sims' => $can('inventory.sims.manage') ? SimLine::query()->visibleTo($user)->where('inventory_sim_lines.status', SimStatus::Suspended->value)->count() : null,
        ];
    }

    /**
     * @return Counts
     */
    private function blank(): array
    {
        return ['in_use' => 0, 'in_stock' => 0, 'broken' => 0, 'missing' => 0];
    }

    /**
     * @return list<string>
     */
    private function statusValues(): array
    {
        return array_map(fn (AssetStatus $status): string => $status->value, self::statuses());
    }
}
