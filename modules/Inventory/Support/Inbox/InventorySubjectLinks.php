<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Inbox;

use App\Support\Modules\Contracts\SubjectLinkSource;
use Illuminate\Support\Facades\Auth;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;

/**
 * Where an asset leads from a notification or an activity row
 * (App\Notifications\SubjectLinks): its holder is taken to "My equipment",
 * where they confirm receipt; a reader who may open the asset's own page is
 * taken there; anyone else (a former holder reading an old notification) to
 * "My equipment" again, never to a page that would refuse them. With nobody
 * signed in (a queued e-mail or push) the reader is the recipient, and the
 * only recipient today is the holding employee.
 */
final class InventorySubjectLinks implements SubjectLinkSource
{
    public function handles(string $type): bool
    {
        return $type === 'inventory_asset';
    }

    public function routeFor(string $type, int $id): ?string
    {
        // The columns AssetPolicy::view reads; a removed asset has no page.
        $asset = Asset::query()->whereKey($id)->first(['id', 'city_id', 'holder_type', 'employee_id']);

        if ($asset === null) {
            return null;
        }

        $reader = Auth::user();

        if ($reader === null) {
            return route('inventory.mine');
        }

        $isHolder = $reader->employee_id !== null
            && $asset->holder_type === HolderType::Employee
            && $asset->employee_id === (int) $reader->employee_id;

        return $isHolder || $reader->cannot('view', $asset) ? route('inventory.mine') : route('inventory.assets.show', $id);
    }
}
