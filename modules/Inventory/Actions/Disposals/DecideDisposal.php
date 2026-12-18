<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Disposals;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Disposal;

/**
 * Approves or rejects a pending disposal request (contracts §5, §6.6, I13).
 * Needs `inventory.approve-disposal` in the asset's city, and the requester
 * can never decide their own request: DisposalPolicy::approve says so and
 * this Action checks it again on the locked row, so no Gate callback can
 * lift it.
 *
 * Approve: one transaction that locks the disposal row, then the asset row,
 * then the open custody (the order the custody Actions use for the last two).
 * The disposal becomes Approved (`decided_by`, `decided_at`, the optional
 * note); the asset becomes Sold (a sale) or Disposed (a disposal or a loss),
 * back in the store column-wise (`holder_type` store, employee and department
 * null); an open custody is closed (`returned_at` now, `received_by` the
 * decider, `condition_in` the asset's condition, `open_marker` null, a system
 * note on a new line). One activity per asset write (`inventory_asset.sold`,
 * `.disposed` or `.lost`), logged without notifying. Reject: the note is
 * required, the disposal becomes Rejected, the asset is not touched.
 * The requester is notified (`inventory_disposal.decided`) after commit.
 */
final class DecideDisposal
{
    /**
     * @throws InvalidAssetState
     * @throws AuthorizationException
     */
    public function handle(Disposal $disposal, bool $approve, ?string $note = null): Disposal
    {
        Gate::authorize('approve', $disposal);

        $note = trim((string) $note);

        if (! $approve && $note === '') {
            throw InvalidAssetState::disposalNoteRequired();
        }

        $actorId = (int) Auth::id();

        return DB::transaction(function () use ($disposal, $approve, $note, $actorId): Disposal {
            $locked = Disposal::query()->lockForUpdate()->findOrFail($disposal->id);

            if ($locked->requested_by === $actorId) {
                throw new AuthorizationException;
            }

            if (! $locked->isPending()) {
                throw InvalidAssetState::disposalDecided();
            }

            if ($approve) {
                $this->retire($locked, $actorId);
            }

            $locked->forceFill([
                'status' => $approve ? DisposalStatus::Approved : DisposalStatus::Rejected,
                'decided_by' => $actorId,
                'decided_at' => now(),
                'decision_note' => $note === '' ? null : $note,
                'pending_marker' => null,
            ])->save();

            return $locked;
        });
    }

    /**
     * Take the asset out of the register: close its open custody, set it
     * Sold or Disposed and log one entry.
     */
    private function retire(Disposal $disposal, int $actorId): void
    {
        $asset = Asset::query()->lockForUpdate()->findOrFail($disposal->asset_id);

        if (! in_array($asset->status, Disposal::REQUESTABLE_STATUSES, true)) {
            throw InvalidAssetState::disposalStatusNotAllowed();
        }

        // It may have gone on a transfer while the request waited: it leaves the register only where it is.
        if ($asset->isOnOpenTransfer()) {
            throw InvalidAssetState::disposalOnOpenTransfer();
        }

        $custody = Custody::query()->where('asset_id', $asset->id)->open()->lockForUpdate()->first();

        if ($custody !== null) {
            $custody->forceFill([
                'returned_at' => now(),
                'received_by' => $actorId,
                'condition_in' => $asset->condition,
                'notes' => ($custody->notes === null || $custody->notes === '' ? '' : $custody->notes."\n").__('inventory.disposals.custody_closed_note'),
                'open_marker' => null,
            ])->save();
        }

        $asset->fill([
            'status' => $disposal->type === DisposalType::Sold ? AssetStatus::Sold : AssetStatus::Disposed,
            'holder_type' => HolderType::Store,
            'employee_id' => null,
            'department_id' => null,
        ])->saveAsActivity('inventory_asset.'.$disposal->type->value, [
            'disposal_id' => $disposal->id,
            'custody_id' => $custody?->id,
        ]);
    }
}
