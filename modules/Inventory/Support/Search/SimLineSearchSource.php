<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Search;

use App\Support\Modules\Contracts\SearchSource;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Support\AssetAccess;

/**
 * SIM lines in the Ask bar, for the people who manage them
 * (`inventory.sims.manage`): found by number (any spelling, a part of it too),
 * holder label, account name or holder name, through SimLine::visibleTo.
 * Each row opens the lines page filtered to that number. Balance and credit
 * limit are never selected, and nothing here reads a licence.
 */
final class SimLineSearchSource implements SearchSource
{
    public function __construct(private readonly AssetAccess $access) {}

    public function key(): string
    {
        return 'inventory-sims';
    }

    public function label(): string
    {
        return (string) __('inventory.hub.search.sims');
    }

    public function icon(): string
    {
        return 'table';
    }

    public function words(): array
    {
        return ['sim', 'sims', 'line', 'lines', 'mobile', 'number', 'خط', 'خطوط', 'شريحة', 'شرائح', 'رقم', 'سيم'];
    }

    public function allows(User $user): bool
    {
        return $this->access->allowsSomewhere($user, 'inventory.sims.manage');
    }

    public function search(User $user, string $term, int $limit): array
    {
        if (trim($term) === '' || $limit < 1 || ! $this->allows($user)) {
            return [];
        }

        $lines = SimLine::query()
            ->visibleTo($user)
            ->search($term)
            ->select(['inventory_sim_lines.id', 'inventory_sim_lines.number', 'inventory_sim_lines.operator', 'inventory_sim_lines.status', 'inventory_sim_lines.employee_id', 'inventory_sim_lines.holder_label'])
            ->with('employee:'.implode(',', Employee::NameColumns))
            ->orderBy('inventory_sim_lines.number')
            ->limit($limit)
            ->get();

        $rows = [];

        foreach ($lines as $line) {
            $rows[] = [
                'title' => $line->number,
                'context' => implode(' · ', array_filter([
                    (string) __("inventory.sims.operators.{$line->operator}"),
                    $line->status->label(),
                    (string) $line->holderName(),
                ], fn (string $part): bool => $part !== '')),
                'href' => route('inventory.sims.index', ['search' => $line->number]),
            ];
        }

        return $rows;
    }
}
