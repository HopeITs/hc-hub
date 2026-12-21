<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Audits;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Enums\AuditResult;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\AuditItem;

/**
 * Records what the audit found for one asset of its list (contracts §5, I14):
 * found, missing or damaged, with an optional note. Repeatable until the audit
 * closes (the last write wins, `checked_by` / `checked_at` follow it). An asset
 * that is not an item of this audit, or that is in transit, is refused and nothing is written. The
 * asset itself is not touched here: CloseAudit applies the results.
 */
final class RecordAuditItem
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Audit $audit, int $assetId, AuditResult $result, ?string $note = null): AuditItem
    {
        Gate::authorize('record', $audit);

        return DB::transaction(function () use ($audit, $assetId, $result, $note): AuditItem {
            $locked = Audit::query()->lockForUpdate()->findOrFail($audit->id);

            if (! $locked->isOpen()) {
                throw InvalidAssetState::auditClosed();
            }

            $item = AuditItem::query()->where('audit_id', $locked->id)->where('asset_id', $assetId)->lockForUpdate()->first();

            if ($item === null) {
                throw InvalidAssetState::notOnAudit();
            }

            // An asset that left on a transfer after the audit started is not counted here (§6.4).
            if (Asset::query()->whereKey($assetId)->whereHas('inTransitItem')->exists()) {
                throw InvalidAssetState::inTransit();
            }

            $note = trim((string) $note);

            $item->forceFill([
                'result' => $result,
                'note' => $note === '' ? null : $note,
                'checked_by' => (int) Auth::id(),
                'checked_at' => now(),
            ])->save();

            return $item;
        });
    }
}
