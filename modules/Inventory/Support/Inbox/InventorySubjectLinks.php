<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Inbox;

use App\Support\Modules\Contracts\SubjectLinkSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Models\License;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\SimPlan;
use Modules\Inventory\Models\Transfer;

/**
 * Where a record of the module leads from a notification or an activity row
 * (App\Notifications\SubjectLinks).
 *
 * An asset: its holder is taken to "My equipment", where they confirm
 * receipt; a reader who may open the asset's own page is taken there; anyone
 * else (a former holder reading an old notification) to "My equipment" again,
 * never to a page that would refuse them. Every other record leads to the
 * page that lists or shows it, and only a signed-in reader who may open that
 * page gets the link (a refused reader gets null, as for a removed record).
 *
 * With nobody signed in (a queued e-mail or push) the reader is the
 * recipient, chosen by permission in InventoryRecipients: the holding
 * employee of an assigned asset, the transfer users of the destination city,
 * the approvers of a disposal's city and the requester of a decided one.
 * Audits, SIM lines, plans and licences notify nobody today, so the record's
 * page is returned.
 *
 * Employees and centers are not handled here: Hr and Tracking own those links.
 */
final class InventorySubjectLinks implements SubjectLinkSource
{
    public function handles(string $type): bool
    {
        return in_array($type, ['inventory_asset', 'inventory_transfer', 'inventory_audit', 'inventory_disposal', 'inventory_sim_line', 'inventory_sim_plan', 'inventory_license'], true);
    }

    public function routeFor(string $type, int $id): ?string
    {
        $reader = Auth::user();

        return match ($type) {
            'inventory_asset' => $this->assetLink($id, $reader),
            'inventory_transfer' => $this->recordLink(Transfer::class, ['id', 'from_city_id', 'to_city_id'], $id, $reader, 'inventory.transfers.show'),
            'inventory_audit' => $this->recordLink(Audit::class, ['id', 'city_id'], $id, $reader, 'inventory.audits.show'),
            'inventory_disposal' => $this->recordLink(Disposal::class, ['id', 'asset_id'], $id, $reader, 'inventory.disposals.index', false),
            'inventory_sim_line' => $this->recordLink(SimLine::class, ['id', 'city_id'], $id, $reader, 'inventory.sims.index', false),
            'inventory_sim_plan' => $this->simPlanLink($id, $reader),
            'inventory_license' => $this->recordLink(License::class, ['id', 'city_id'], $id, $reader, 'inventory.licenses.index', false),
            default => null,
        };
    }

    /**
     * Where $reader goes for an asset they hold or may open: "My equipment"
     * for its holder or for someone who may not open it, else its own page.
     * Needs the columns AssetPolicy::view reads: city_id, holder_type and
     * employee_id. With no reader (an e-mail or push) it is "My equipment".
     */
    public function assetRoute(Asset $asset, ?User $reader): string
    {
        if ($reader === null) {
            return route('inventory.mine');
        }

        $isHolder = $reader->employee_id !== null
            && $asset->holder_type === HolderType::Employee
            && $asset->employee_id === (int) $reader->employee_id;

        return $isHolder || $reader->cannot('view', $asset) ? route('inventory.mine') : route('inventory.assets.show', $asset->getKey());
    }

    private function assetLink(int $id, ?User $reader): ?string
    {
        // The columns AssetPolicy::view reads; a removed asset has no page.
        $asset = Asset::query()->whereKey($id)->first(['id', 'city_id', 'holder_type', 'employee_id']);

        return $asset === null ? null : $this->assetRoute($asset, $reader);
    }

    /**
     * The page of a record: for a signed-in reader only when its policy lets
     * them view the record, for nobody signed in always; null when the record
     * is gone. Only the columns the policy reads are selected (never a key or
     * a price).
     *
     * @param  class-string<Model>  $model
     * @param  list<string>  $columns
     */
    private function recordLink(string $model, array $columns, int $id, ?User $reader, string $route, bool $withKey = true): ?string
    {
        $record = $model::query()->find($id, $columns);

        if ($record === null || ($reader !== null && $reader->cannot('view', $record))) {
            return null;
        }

        return $withKey ? route($route, $id) : route($route);
    }

    /**
     * A SIM plan has no policy of its own: whoever manages lines manages plans.
     */
    private function simPlanLink(int $id, ?User $reader): ?string
    {
        if (! SimPlan::query()->whereKey($id)->exists() || ($reader !== null && $reader->cannot('managePlans', SimLine::class))) {
            return null;
        }

        return route('inventory.sims.index');
    }
}
