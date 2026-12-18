<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Audits;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AuditResult;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\AuditItem;

/**
 * "Found but not on the list" (I14, a contract addition): an asset registered
 * elsewhere is added to the audit with the result Found and a note. It does
 * NOT move the asset (only a transfer does); the close summary lists it as a
 * discrepancy. The asset must be one the user may view (a missing or unseen
 * id is refused alike, so ids cannot be probed), not sold / disposed, not in
 * transit and not already on the list.
 */
final class AddAuditItem
{
    /**
     * @throws InvalidAssetState
     */
    public function handle(Audit $audit, int $assetId, ?string $note = null): AuditItem
    {
        Gate::authorize('record', $audit);

        /** @var User $user */
        $user = Auth::user();

        return DB::transaction(function () use ($audit, $assetId, $note, $user): AuditItem {
            $locked = Audit::query()->lockForUpdate()->findOrFail($audit->id);

            if (! $locked->isOpen()) {
                throw InvalidAssetState::auditClosed();
            }

            $asset = Asset::query()->visibleTo($user)->lockForUpdate()->find($assetId);

            if ($asset === null || $asset->status->isTerminal()) {
                throw InvalidAssetState::auditAssetUnavailable();
            }

            if ($asset->isInTransit()) {
                throw InvalidAssetState::inTransit();
            }

            if (AuditItem::query()->where('audit_id', $locked->id)->where('asset_id', $asset->id)->exists()) {
                throw InvalidAssetState::alreadyOnAudit();
            }

            $note = trim((string) $note);

            return AuditItem::query()->create([
                'audit_id' => $locked->id,
                'asset_id' => $asset->id,
                'result' => AuditResult::Found,
                'note' => $note === '' ? null : $note,
                'is_added' => true,
                'checked_by' => (int) Auth::id(),
                'checked_at' => now(),
            ]);
        });
    }
}
