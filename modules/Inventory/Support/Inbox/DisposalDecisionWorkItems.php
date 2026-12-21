<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Inbox;

use App\Support\Modules\Contracts\WorkItemSource;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\Desk\InventoryQueues;

/**
 * Disposal requests waiting for the user's decision, as a source of "Waiting
 * on me": an approver of the asset's city, never the person who asked. It
 * reads InventoryQueues, the query form of DisposalPolicy::approve; each item
 * leads to the disposals page, where the decision is made. No price is read.
 */
final class DisposalDecisionWorkItems implements WorkItemSource
{
    public function __construct(private readonly InventoryQueues $queues, private readonly AssetAccess $access) {}

    public function key(): string
    {
        return 'inventory-disposals';
    }

    public function label(): string
    {
        return (string) __('inventory.hub.sources.disposals');
    }

    public function allows(User $user): bool
    {
        return $this->access->allowsSomewhere($user, 'inventory.approve-disposal');
    }

    public function href(User $user): string
    {
        return route('inventory.disposals.index');
    }

    public function count(User $user): int
    {
        return $this->queues->counts($user)['disposals'];
    }

    public function items(User $user): array
    {
        $href = route('inventory.disposals.index');

        return array_values($this->queues->disposalsToDecide($user)->map(fn (Disposal $disposal): array => [
            'ref' => "inventory-disposal:{$disposal->id}:decide",
            'title' => (string) $disposal->asset?->asset_tag,
            'context' => (string) __('inventory.hub.disposal.context', ['type' => $disposal->type->label()]),
            'href' => $href,
            'since' => $disposal->created_at,
            'urgent' => false,
        ])->all());
    }
}
