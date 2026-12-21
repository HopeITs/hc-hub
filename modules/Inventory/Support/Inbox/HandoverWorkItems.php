<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Inbox;

use App\Support\Modules\Contracts\WorkItemSource;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\Desk\DeviceLabel;
use Modules\Inventory\Support\Desk\InventoryQueues;
use Modules\Inventory\Support\Desk\Lateness;

/**
 * Devices handed to the user that they have not confirmed yet, as a source
 * of "Waiting on me". It reads InventoryQueues (the list "Waiting for your
 * confirmation" on My equipment reads the same query), and each item leads
 * to My equipment, where the holder confirms. An item is urgent once it is
 * past the same threshold as the reminder alert (I18).
 */
final class HandoverWorkItems implements WorkItemSource
{
    public function __construct(
        private readonly InventoryQueues $queues,
        private readonly Lateness $lateness,
    ) {}

    public function key(): string
    {
        return 'inventory-handovers';
    }

    public function label(): string
    {
        return (string) __('inventory.hub.sources.handovers');
    }

    public function allows(User $user): bool
    {
        return $user->employee_id !== null && $user->can('inventory.view-own');
    }

    public function href(User $user): string
    {
        return route('inventory.mine');
    }

    public function count(User $user): int
    {
        return $this->queues->counts($user)['handovers'];
    }

    public function items(User $user): array
    {
        $href = route('inventory.mine');

        return array_values($this->queues->handovers($user)->map(fn (Custody $custody): array => [
            'ref' => "inventory-custody:{$custody->id}:acknowledge",
            'title' => (string) $custody->asset?->asset_tag,
            'context' => (string) __('inventory.hub.handover.context', ['device' => $custody->asset === null ? '' : DeviceLabel::of($custody->asset)]),
            'href' => $href,
            'since' => $custody->handed_at,
            'urgent' => $this->lateness->exceeds($custody->handed_at, 'inventory_handover_unacknowledged_days'),
        ])->all());
    }
}
