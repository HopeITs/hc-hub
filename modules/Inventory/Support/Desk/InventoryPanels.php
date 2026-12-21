<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Desk;

use App\Support\Modules\Contracts\DeskPanelSource;
use Closure;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;

/**
 * Inventory's Desk panel (I17): one "Inventory" panel, "inventory-overview",
 * drawn by inventory::desk.overview. For someone with city or all scope it
 * counts the register by status in their scope and shows the queues they
 * hold; for an employee with only `inventory.view-own` it is a short
 * "my equipment" summary. It is offered to anyone holding a view right, and
 * is placed by nobody by default: no page is dragged onto it and no role
 * starts with it (the developer's decision), so each person adds it from the
 * Add list. Texts are inventory.hub.panel.*.
 */
final class InventoryPanels implements DeskPanelSource
{
    public const string Prefix = 'inventory-';

    public const string Overview = 'inventory-overview';

    public function owns(string $id): bool
    {
        return str_starts_with($id, self::Prefix);
    }

    public function component(string $id): string
    {
        return 'inventory::desk.overview';
    }

    public function kind(): string
    {
        return 'work';
    }

    /**
     * @return array<string, string>
     */
    public function routePanels(): array
    {
        return [];
    }

    /**
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public function roleLayouts(): array
    {
        return [];
    }

    /**
     * @return array<string, array{icon: string, size: string, rows: int, register: string|null, allows: Closure(User): bool, title: string, description: string, locked: string, kind: string}>
     */
    public function definitions(): array
    {
        return [
            self::Overview => [
                'icon' => 'grid',
                'size' => 'M',
                'rows' => 4,
                'register' => Route::has('inventory.overview') ? 'inventory.overview' : null,
                'allows' => fn (User $user): bool => $user->canAny(['inventory.view-own', 'inventory.view-city', 'inventory.view-all']),
                'title' => 'inventory.hub.panel.title',
                'description' => 'inventory.hub.panel.description',
                'locked' => 'inventory.hub.panel.locked',
                'kind' => $this->kind(),
            ],
        ];
    }
}
