<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Inbox;

use App\Support\Modules\Contracts\WorkItemSource;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\Desk\InventoryQueues;
use Modules\Inventory\Support\Desk\Lateness;

/**
 * Transfers in transit to a city where the user holds `inventory.transfer`,
 * as a source of "Waiting on me": the destination confirms what arrived. It
 * reads InventoryQueues (the "incoming" tab of the transfers page reads the
 * same query), and each item leads to its transfer. An item is urgent once it
 * is past the same threshold as the stuck-transfer alert (I18).
 */
final class IncomingTransferWorkItems implements WorkItemSource
{
    public function __construct(
        private readonly InventoryQueues $queues,
        private readonly AssetAccess $access,
        private readonly Lateness $lateness,
    ) {}

    public function key(): string
    {
        return 'inventory-transfers';
    }

    public function label(): string
    {
        return (string) __('inventory.hub.sources.transfers');
    }

    public function allows(User $user): bool
    {
        return $this->access->allowsSomewhere($user, 'inventory.transfer');
    }

    public function href(User $user): string
    {
        return route('inventory.transfers.index');
    }

    public function count(User $user): int
    {
        return $this->queues->counts($user)['transfers'];
    }

    public function items(User $user): array
    {
        return array_values($this->queues->incomingTransfers($user)->map(fn (Transfer $transfer): array => [
            'ref' => "inventory-transfer:{$transfer->id}:receive",
            'title' => $transfer->reference,
            'context' => (string) trans_choice('inventory.hub.transfer.context', (int) $transfer->getAttribute('items_count'), [
                'city' => City::nameOf($transfer->from_city_id),
                'count' => (int) $transfer->getAttribute('items_count'),
            ]),
            'href' => route('inventory.transfers.show', $transfer->id),
            'since' => $transfer->sent_at,
            'urgent' => $this->lateness->exceeds($transfer->sent_at, 'inventory_transfer_stuck_days'),
        ])->all());
    }
}
