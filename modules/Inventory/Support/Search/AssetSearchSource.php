<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Search;

use App\Support\Modules\Contracts\SearchSource;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Support\Desk\DeviceLabel;
use Modules\Inventory\Support\Inbox\InventorySubjectLinks;

/**
 * Devices in the Ask bar: found by asset tag, serial number, brand or model.
 *
 * Who is found is the register's own rule, Asset::visibleTo (everything with
 * `inventory.view-all`, the user's cities with `inventory.view-city`, what
 * they hold with `inventory.view-own`), and every row leads where
 * InventorySubjectLinks sends this reader, never to a page that would refuse
 * them. A row names the tag, category, brand, model and serial; no price,
 * invoice or holder is selected, and licences are not searched at all.
 */
final class AssetSearchSource implements SearchSource
{
    /**
     * The columns a row reads: those the label and the link rule need.
     *
     * @var list<string>
     */
    private const array Columns = [
        'inventory_assets.id', 'inventory_assets.asset_tag', 'inventory_assets.category_id', 'inventory_assets.brand',
        'inventory_assets.model', 'inventory_assets.serial_number', 'inventory_assets.city_id',
        'inventory_assets.holder_type', 'inventory_assets.employee_id',
    ];

    public function __construct(private readonly InventorySubjectLinks $links) {}

    public function key(): string
    {
        return 'inventory-assets';
    }

    public function label(): string
    {
        return (string) __('inventory.hub.search.assets');
    }

    public function icon(): string
    {
        return 'grid';
    }

    public function words(): array
    {
        return ['asset', 'assets', 'device', 'devices', 'equipment', 'inventory', 'laptop', 'جهاز', 'اجهزه', 'أجهزة', 'أصل', 'اصول', 'أصول', 'معدات', 'مخزون'];
    }

    public function allows(User $user): bool
    {
        return $user->canAny(['inventory.view-own', 'inventory.view-city', 'inventory.view-all']);
    }

    public function search(User $user, string $term, int $limit): array
    {
        $words = preg_split('/\s+/u', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === [] || $limit < 1) {
            return [];
        }

        $assets = Asset::query()
            ->visibleTo($user)
            ->tap(function (Builder $query) use ($words): void {
                foreach ($words as $word) {
                    $query->search($word);
                }
            })
            ->select(self::Columns)
            ->with('category:id,name_en,name_ar')
            ->orderBy('inventory_assets.asset_tag')
            ->limit($limit)
            ->get();

        $rows = [];

        foreach ($assets as $asset) {
            $rows[] = [
                'title' => $asset->asset_tag,
                'context' => implode(' · ', array_filter([DeviceLabel::of($asset), (string) $asset->serial_number], fn (string $part): bool => $part !== '')),
                'href' => $this->links->assetRoute($asset, $user),
            ];
        }

        return $rows;
    }
}
