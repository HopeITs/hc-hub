<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Timeline;

use App\Support\Modules\Contracts\TimelineSource;
use Carbon\CarbonImmutable;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\Desk\DeviceLabel;
use Modules\Inventory\Support\Hr\EmployeeEquipment;

/**
 * Asset custody on an employee's timeline: one entry when a device was handed
 * to them and one when they gave it back, read from the custody table (the
 * lasting record), never from the activity log.
 *
 * Who may read is the "Asset custody" tab's own rule and what they read comes
 * through EmployeeEquipment, so a city-scoped viewer never reads an asset
 * outside Asset::visibleTo. A custody that came from an HR checklist line is
 * left out: Hr's own Equipment source lists those from the checklist, and one
 * hand-over must not appear twice. An entry links to the asset only when the
 * viewer may open it; no price, invoice or serial number is read.
 */
final class CustodyTimelineSource implements TimelineSource
{
    public function __construct(private readonly EmployeeEquipment $equipment) {}

    public function key(): string
    {
        return 'asset-custody';
    }

    public function label(): string
    {
        return (string) __('inventory.hub.timeline.source');
    }

    public function icon(): string
    {
        return 'tag';
    }

    public function allows(User $viewer, int $employeeId): bool
    {
        return $this->equipment->canView($viewer, $employeeId);
    }

    public function entries(User $viewer, int $employeeId): array
    {
        $entries = [];

        foreach ($this->equipment->custodies($viewer, $employeeId, withoutChecklist: true) as $custody) {
            $detail = $this->detailOf($custody);
            $href = $this->hrefOf($viewer, $custody);

            $entries[] = ['date' => CarbonImmutable::instance($custody->handed_at), 'title' => (string) __('inventory.hub.timeline.received'), 'detail' => $detail, 'href' => $href];

            if ($custody->returned_at !== null) {
                $entries[] = ['date' => CarbonImmutable::instance($custody->returned_at), 'title' => (string) __('inventory.hub.timeline.returned'), 'detail' => $detail, 'href' => $href];
            }
        }

        return $entries;
    }

    private function detailOf(Custody $custody): ?string
    {
        $asset = $custody->asset;

        if ($asset === null) {
            return null;
        }

        $label = DeviceLabel::of($asset);

        return $label === '' ? $asset->asset_tag : $asset->asset_tag.' · '.$label;
    }

    private function hrefOf(User $viewer, Custody $custody): ?string
    {
        $asset = $custody->asset;

        if ($asset === null || $asset->trashed() || $viewer->cannot('view', $asset)) {
            return null;
        }

        return route('inventory.assets.show', $asset->getKey());
    }
}
