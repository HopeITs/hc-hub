<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Custody;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/**
 * Takes an asset back from its holder (contracts §5, D7): the open custody
 * closes, the asset goes back to the IT store of its city in stock, or broken
 * when it came back poor and `$markBroken` is set, and its condition becomes
 * the returned one. The return note is added on a new line after the
 * hand-over note. Logs one `inventory_asset.returned` activity on the asset.
 */
final class ReturnAsset
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Custody $custody, AssetCondition $conditionIn, ?string $notes = null,
        bool $markBroken = false): Custody
    {
        Gate::authorize('return', $custody->asset()->firstOrFail());

        if ($markBroken && $conditionIn !== AssetCondition::Poor) {
            throw InvalidAssetState::markBrokenNeedsPoor();
        }

        return DB::transaction(function () use ($custody, $conditionIn, $notes, $markBroken): Custody {
            $asset = Asset::query()->lockForUpdate()->findOrFail($custody->asset_id);
            $locked = Custody::query()->whereKey($custody->id)->where('asset_id', $asset->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw InvalidAssetState::custodyClosed();
            }

            if ($asset->isInTransit()) {
                throw InvalidAssetState::inTransit();
            }

            $locked->forceFill([
                'returned_at' => now(),
                'received_by' => (int) Auth::id(),
                'condition_in' => $conditionIn,
                'notes' => self::appendNote($locked->notes, $notes),
                'open_marker' => null,
            ])->save();

            $asset->fill([
                'status' => $markBroken ? AssetStatus::Broken : AssetStatus::InStock,
                'holder_type' => HolderType::Store,
                'employee_id' => null,
                'department_id' => null,
                'condition' => $conditionIn,
            ])->saveAsActivity('inventory_asset.returned', ['custody_id' => $locked->id]);

            $locked->setRelation('asset', $asset);

            return $locked;
        });
    }

    /**
     * The custody keeps one notes column: the return note goes on a new
     * line after the hand-over note; a blank one adds nothing.
     */
    private static function appendNote(?string $existing, ?string $note): ?string
    {
        $note = trim((string) $note);

        if ($note === '') {
            return $existing;
        }

        return $existing === null || $existing === '' ? $note : $existing."\n".$note;
    }
}
