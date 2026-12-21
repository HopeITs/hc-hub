<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Transfers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Transfer;

/**
 * Cancels a draft (contracts §5): source side only; a transfer in transit,
 * received or already cancelled is refused. The items stay as a record but
 * no longer count as an open transfer, so their assets are free again.
 */
final class CancelTransfer
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Transfer $transfer): Transfer
    {
        Gate::authorize('cancel', $transfer);

        return DB::transaction(function () use ($transfer): Transfer {
            $locked = Transfer::query()->lockForUpdate()->findOrFail($transfer->id);

            if (! $locked->isDraft()) {
                throw InvalidAssetState::transferNotDraft();
            }

            $locked->forceFill(['status' => TransferStatus::Cancelled])->save();
            $locked->logActivity('inventory_transfer.cancelled');

            return $locked;
        });
    }
}
