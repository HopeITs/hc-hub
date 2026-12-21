<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Transfers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Transfer;

/**
 * Sends a draft: Draft → InTransit with `sent_by` / `sent_at` (contracts §5).
 * Source side only; an empty draft is refused. Under the locks every asset
 * is checked again (in stock, still in the source city, no open custody): an
 * asset handed over while the draft waited fails the send, naming its tag.
 * The assets do not move (§6.5). Logs `inventory_transfer.sent`, the one
 * entry that notifies: the users holding `inventory.transfer` in the
 * destination city, after commit (§8).
 */
final class SendTransfer
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Transfer $transfer): Transfer
    {
        Gate::authorize('send', $transfer);

        /** @var User $actor */
        $actor = Auth::user();

        return DB::transaction(function () use ($transfer, $actor): Transfer {
            $locked = Transfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if (! $locked->isDraft()) {
                throw InvalidAssetState::transferNotDraft();
            }

            $ids = $locked->items()->orderBy('asset_id')->pluck('asset_id')->map(fn (mixed $id): int => (int) $id)->all();

            if ($ids === []) {
                throw InvalidAssetState::transferEmpty();
            }

            $assets = Asset::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $handedOver = Custody::query()->whereIn('asset_id', $ids)->open()->pluck('asset_id')->map(fn (mixed $id): int => (int) $id)->all();

            foreach ($assets as $asset) {
                if ($asset->status !== AssetStatus::InStock || $asset->city_id !== $locked->from_city_id || in_array($asset->id, $handedOver, true)) {
                    throw InvalidAssetState::transferAssetNotSendable($asset->asset_tag);
                }
            }

            if ($assets->count() !== count($ids)) {
                throw InvalidAssetState::transferUnknownAsset();
            }

            $locked->forceFill([
                'status' => TransferStatus::InTransit,
                'sent_by' => $actor->id,
                'sent_at' => now(),
            ])->save();

            $locked->logActivity('inventory_transfer.sent', notify: true);

            return $locked;
        });
    }
}
