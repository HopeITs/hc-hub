<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Desk;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\AssetAccess;

/**
 * What waits on a user in Inventory: the one definition the "Waiting on me"
 * sources and the Desk panel both read (I17), built only from the module's
 * own scopes and AssetAccess, so no visibility rule is written twice.
 *
 * The four queues, each as a query (the page that lists it may read the same
 * query), as rows and as a count:
 *  - my unconfirmed handovers: open custodies of the user's employee not yet acknowledged;
 *  - incoming transfers: in transit to a city where the user holds `inventory.transfer`;
 *  - disposals to decide: pending, in a city where the user holds `inventory.approve-disposal`, not asked for by the user;
 *  - open audits in the user's scope.
 *
 * Bound scoped: rows, counts and the status figures are read once per user
 * and request; a later request reads again. The number of queries depends on
 * the queues, never on the number of assets.
 */
final class InventoryQueues
{
    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(private readonly AssetAccess $access) {}

    /**
     * The handovers of the user's own employee that wait for their confirmation
     * (the "waiting for your confirmation" list of My equipment).
     *
     * @return Builder<Custody>
     */
    public function handoverQuery(User $user): Builder
    {
        $query = $this->unconfirmedQuery();

        if ($user->employee_id === null || ! $user->can('inventory.view-own')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('inventory_custodies.employee_id', (int) $user->employee_id);
    }

    /**
     * Every unconfirmed handover of an asset in the user's scope (Asset::visibleTo),
     * whoever holds it: what the overview counts and the asset register's
     * "unconfirmed hand-overs" filter lists.
     *
     * @return Builder<Custody>
     */
    public function visibleHandoverQuery(User $user): Builder
    {
        return $this->unconfirmedQuery()->whereIn(
            'inventory_custodies.asset_id',
            Asset::query()->visibleTo($user)->select('inventory_assets.id'),
        );
    }

    /**
     * Transfers in transit to a city where the user holds `inventory.transfer`
     * (the "incoming" tab of the transfers page).
     *
     * @return Builder<Transfer>
     */
    public function incomingTransferQuery(User $user): Builder
    {
        $cityIds = $this->access->cityIds($user, 'inventory.transfer');

        return Transfer::query()
            ->visibleTo($user)
            ->where('inventory_transfers.status', TransferStatus::InTransit->value)
            ->when($cityIds !== null, fn (Builder $query) => $query->whereIn('inventory_transfers.to_city_id', $cityIds));
    }

    /**
     * Pending disposals the user may decide: in a city where they hold
     * `inventory.approve-disposal`, and not their own request (the query form
     * of DisposalPolicy::approve).
     *
     * @return Builder<Disposal>
     */
    public function disposalQuery(User $user): Builder
    {
        $cityIds = $this->access->cityIds($user, 'inventory.approve-disposal');
        $query = Disposal::query()
            ->visibleTo($user)
            ->where('inventory_disposals.status', DisposalStatus::Pending->value)
            ->where('inventory_disposals.requested_by', '!=', (int) $user->getKey());

        if ($cityIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->when($cityIds !== null, fn (Builder $query) => $query->whereIn(
            'inventory_disposals.asset_id',
            Asset::query()->withTrashed()->select('id')->whereIn('city_id', $cityIds),
        ));
    }

    /**
     * Audits not closed yet, in the user's scope.
     *
     * @return Builder<Audit>
     */
    public function auditQuery(User $user): Builder
    {
        return Audit::query()->open()->visibleTo($user);
    }

    /**
     * The unconfirmed handovers, oldest first, each with the device it names.
     *
     * @return Collection<int, Custody>
     */
    public function handovers(User $user): Collection
    {
        return $this->remember('handovers', $user, fn (): Collection => $this->handoverQuery($user)
            ->with(['asset' => fn ($asset) => $asset->select(['id', 'asset_tag', 'category_id', 'brand', 'model'])->with('category:id,name_en,name_ar')])
            ->orderBy('inventory_custodies.handed_at')
            ->orderBy('inventory_custodies.id')
            ->get());
    }

    /**
     * The incoming transfers, longest in transit first.
     *
     * @return Collection<int, Transfer>
     */
    public function incomingTransfers(User $user): Collection
    {
        return $this->remember('transfers', $user, fn (): Collection => $this->incomingTransferQuery($user)
            ->withCount('items')
            ->orderBy('inventory_transfers.sent_at')
            ->orderBy('inventory_transfers.id')
            ->get());
    }

    /**
     * The disposals to decide, oldest first, each with the tag of its asset.
     *
     * @return Collection<int, Disposal>
     */
    public function disposalsToDecide(User $user): Collection
    {
        return $this->remember('disposals', $user, fn (): Collection => $this->disposalQuery($user)
            ->with(['asset' => fn ($asset) => $asset->select(['id', 'asset_tag'])])
            ->orderBy('inventory_disposals.created_at')
            ->orderBy('inventory_disposals.id')
            ->get());
    }

    /**
     * The open audits, longest open first, with how far each has got.
     *
     * @return Collection<int, Audit>
     */
    public function openAudits(User $user): Collection
    {
        return $this->remember('audits', $user, fn (): Collection => $this->auditQuery($user)
            ->with('center:id,name_en,name_ar')
            ->withCount(['items', 'items as recorded_count' => fn ($items) => $items->whereNotNull('result')])
            ->orderBy('inventory_audits.started_at')
            ->orderBy('inventory_audits.id')
            ->get());
    }

    /**
     * How many wait in each queue.
     *
     * @return array{handovers: int, transfers: int, disposals: int, audits: int}
     */
    public function counts(User $user): array
    {
        return $this->remember('counts', $user, fn (): array => [
            'handovers' => $this->handoverQuery($user)->count(),
            'transfers' => $this->incomingTransferQuery($user)->count(),
            'disposals' => $this->disposalQuery($user)->count(),
            'audits' => $this->auditQuery($user)->count(),
        ]);
    }

    /**
     * Assets in the user's scope by status (one grouped query), every status present.
     *
     * @return array<string, int>
     */
    public function statusCounts(User $user): array
    {
        return $this->remember('statuses', $user, function () use ($user): array {
            $found = Asset::query()->visibleTo($user)
                ->toBase()
                ->selectRaw('inventory_assets.status as status, count(*) as total')
                ->groupBy('inventory_assets.status')
                ->pluck('total', 'status');

            $counts = [];

            foreach (AssetStatus::cases() as $status) {
                $counts[$status->value] = (int) ($found[$status->value] ?? 0);
            }

            return $counts;
        });
    }

    /**
     * What the user's own employee holds, and how much of it still waits for
     * their confirmation. Zero for someone with no employee or no right.
     *
     * @return array{held: int, pending: int}
     */
    public function equipment(User $user): array
    {
        return $this->remember('equipment', $user, function () use ($user): array {
            if ($user->employee_id === null || ! $user->can('inventory.view-own')) {
                return ['held' => 0, 'pending' => 0];
            }

            return [
                'held' => Asset::query()->heldBy((int) $user->employee_id)->count(),
                'pending' => $this->counts($user)['handovers'],
            ];
        });
    }

    /**
     * Everything the Desk panel draws, for one user: the register by status
     * and the queues they hold for an operator (city or all scope), their own
     * equipment for anyone who holds some, and nothing for a user with no
     * inventory right.
     *
     * @return array{viewable: bool, operator: bool, statuses: array<string, int>, queues: array<string, int>, mine: array{held: int, pending: int}|null}
     */
    public function overview(User $user): array
    {
        return $this->remember('overview', $user, function () use ($user): array {
            if (! $user->canAny(['inventory.view-own', 'inventory.view-city', 'inventory.view-all'])) {
                return ['viewable' => false, 'operator' => false, 'statuses' => [], 'queues' => [], 'mine' => null];
            }

            $operator = $user->can('viewAny', Asset::class);
            $queues = [];

            if ($operator) {
                $counts = $this->counts($user);

                foreach (['transfers' => 'inventory.transfer', 'disposals' => 'inventory.approve-disposal', 'audits' => 'inventory.audit'] as $queue => $permission) {
                    if ($this->access->allowsSomewhere($user, $permission)) {
                        $queues[$queue] = $counts[$queue];
                    }
                }
            }

            $mine = $user->can('inventory.view-own') && $user->employee_id !== null ? $this->equipment($user) : null;

            return [
                'viewable' => true,
                'operator' => $operator,
                'statuses' => $operator ? $this->statusCounts($user) : [],
                'queues' => $queues,
                'mine' => $mine,
            ];
        });
    }

    /**
     * Open custodies of an employee that nobody has confirmed, of an asset that still exists.
     *
     * @return Builder<Custody>
     */
    private function unconfirmedQuery(): Builder
    {
        return Custody::query()
            ->open()
            ->where('inventory_custodies.holder_type', HolderType::Employee->value)
            ->whereNull('inventory_custodies.acknowledged_at')
            ->whereHas('asset');
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $resolve
     * @return TValue
     */
    private function remember(string $name, User $user, Closure $resolve): mixed
    {
        $key = $name.':'.$user->getKey();

        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $resolve();
        }

        return $this->memo[$key];
    }
}
