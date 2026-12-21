<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Inbox;

use App\Support\Modules\Contracts\WorkItemSource;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\Desk\InventoryQueues;

/**
 * Audits still open in the user's scope, as a source of "Waiting on me": the
 * people who hold `inventory.audit` there record the results and close them.
 * It reads InventoryQueues (the audits page lists the same open audits first);
 * each item leads to its audit.
 */
final class OpenAuditWorkItems implements WorkItemSource
{
    public function __construct(private readonly InventoryQueues $queues, private readonly AssetAccess $access) {}

    public function key(): string
    {
        return 'inventory-audits';
    }

    public function label(): string
    {
        return (string) __('inventory.hub.sources.audits');
    }

    public function allows(User $user): bool
    {
        return $this->access->allowsSomewhere($user, 'inventory.audit');
    }

    public function href(User $user): string
    {
        return route('inventory.audits.index');
    }

    public function count(User $user): int
    {
        return $this->queues->counts($user)['audits'];
    }

    public function items(User $user): array
    {
        return array_values($this->queues->openAudits($user)->map(fn (Audit $audit): array => [
            'ref' => "inventory-audit:{$audit->id}:record",
            'title' => (string) __('inventory.hub.audit.title', ['place' => $audit->center->name ?? City::nameOf($audit->city_id)]),
            'context' => (string) __('inventory.audits.progress_of', [
                'recorded' => (int) $audit->getAttribute('recorded_count'),
                'total' => (int) $audit->getAttribute('items_count'),
            ]),
            'href' => route('inventory.audits.show', $audit->id),
            'since' => $audit->started_at,
            'urgent' => false,
        ])->all());
    }
}
