<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Audits;

use App\Notifications\ActivityRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Hr\Models\Contract;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\AuditItem;
use Modules\Inventory\Models\Custody;

/**
 * Starts a stock-take of a city, or of one center of it (contracts §5, I14),
 * and snapshots its list: every asset that is not sold or disposed and is
 * registered in the city (and center), plus, for a center audit, the assets
 * of that city held through an open custody by an employee with a running
 * contract at the center or by the center itself (an asset registered in
 * another city is never listed, whoever holds it). Assets on their way to another city are left
 * out. One open audit at a time: a whole-city audit blocks every other open
 * audit of its city, and a center audit blocks a whole-city one and another
 * of the same center (two centers of a city may be audited together). The rule
 * is held under a lock on the city row, as AssetTagGenerator does; there is
 * no database guard (a unique index cannot express "NULL center = whole city").
 * Logs one `inventory_audit.started` activity.
 */
final class StartAudit
{
    private const int InsertChunk = 500;

    /**
     * @throws InvalidAssetState
     */
    public function handle(City $city, ?Center $center): Audit
    {
        Gate::authorize('start', [Audit::class, $city->id]);

        if ($center !== null && (int) $center->city_id !== $city->id) {
            throw InvalidAssetState::centerOutsideCity();
        }

        return DB::transaction(function () use ($city, $center): Audit {
            DB::table('cities')->where('id', $city->id)->lockForUpdate()->value('id');

            $open = Audit::query()->open()->where('city_id', $city->id)->get(['id', 'center_id']);

            $conflicts = $center === null
                ? $open->isNotEmpty()
                : $open->contains(fn (Audit $audit): bool => $audit->center_id === null || $audit->center_id === $center->id);

            if ($conflicts) {
                throw InvalidAssetState::auditAlreadyOpen();
            }

            $audit = Audit::query()->create([
                'city_id' => $city->id,
                'center_id' => $center?->id,
                'started_by' => (int) Auth::id(),
                'started_at' => now(),
            ]);

            $count = $this->snapshot($audit, $city, $center);

            app(ActivityRecorder::class)->record($audit, 'inventory_audit.started', [], ['items' => $count], false);

            return $audit;
        });
    }

    /**
     * Insert one item per expected asset, in chunks; returns how many.
     */
    private function snapshot(Audit $audit, City $city, ?Center $center): int
    {
        $terminal = array_map(
            fn (AssetStatus $status): string => $status->value,
            array_filter(AssetStatus::cases(), fn (AssetStatus $status): bool => $status->isTerminal()),
        );

        $query = Asset::query()->whereNotIn('status', $terminal)
            // An asset on a transfer in transit is not where the audit can count it.
            ->whereDoesntHave('inTransitItem')
            ->orderBy('id');

        if ($center === null) {
            $query->where('city_id', $city->id);
        } else {
            $query->where(fn (Builder $expected) => $expected
                ->where(fn (Builder $registered) => $registered->where('city_id', $city->id)->where('center_id', $center->id))
                ->orWhere(fn (Builder $held) => $held->where('city_id', $city->id)->whereIn('id', $this->heldAtCenter($center))));
        }

        $now = now();
        $total = 0;

        $query->select('id')->chunkById(self::InsertChunk, function ($assets) use ($audit, $now, &$total): void {
            $rows = [];

            foreach ($assets as $asset) {
                $rows[] = [
                    'audit_id' => $audit->id,
                    'asset_id' => $asset->id,
                    'is_added' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($rows !== []) {
                AuditItem::query()->insert($rows);
                $total += count($rows);
            }
        });

        return $total;
    }

    /**
     * The ids of assets in an open custody of the center, or of an employee
     * with a running contract on a position at the center.
     *
     * @return Builder<Custody>
     */
    private function heldAtCenter(Center $center): Builder
    {
        return Custody::query()->open()->select('asset_id')->where(fn (Builder $held) => $held
            ->where(fn (Builder $byCenter) => $byCenter->where('holder_type', HolderType::Center->value)->where('center_id', $center->id))
            ->orWhere(fn (Builder $byEmployee) => $byEmployee
                ->where('holder_type', HolderType::Employee->value)
                ->whereIn('employee_id', Contract::query()->activeNow()->atCenter($center->id)->select('employee_id'))));
    }
}
