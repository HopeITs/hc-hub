<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Transfers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\TransferAssets;
use Modules\Inventory\Support\TransferReference;

/**
 * Starts a transfer as a draft (contracts §5, §6.3). The source is the
 * actor's city (`inventory.transfer` there, TransferPolicy::create); the
 * destination is another city, or another center of the same one, whose
 * center (if given) is active and in that city. Every asset must exist, be in
 * the source city (and center), in stock, with no open custody and on no
 * open transfer: one refused id rejects the whole batch and nothing is
 * written. Duplicate ids count once. The assets do not move (§6.5).
 *
 * `$data`: `from_city_id`, `from_center_id?`, `to_city_id`, `to_center_id?`,
 * `notes?`.
 */
final class CreateTransfer
{
    public function __construct(private readonly TransferAssets $assets, private readonly TransferReference $references) {}

    /**
     * @param  array<string, mixed>  $data  `from_city_id`, `from_center_id?`, `to_city_id`, `to_center_id?`, `notes?`
     * @param  array<int, mixed>  $assetIds
     *
     * @throws InvalidAssetState
     */
    public function handle(array $data, array $assetIds): Transfer
    {
        $fromCityId = (int) ($data['from_city_id'] ?? 0);

        Gate::authorize('create', [Transfer::class, $fromCityId]);

        /** @var User $actor */
        $actor = Auth::user();
        $ids = $this->assets->normalise($assetIds);

        return DB::transaction(function () use ($data, $ids, $fromCityId, $actor): Transfer {
            $assets = $this->assets->lock($ids);

            [$fromCenterId, $toCityId, $toCenterId] = $this->places($data, $fromCityId);
            $this->assets->ensureTransferable($assets, $fromCityId, $fromCenterId);

            $notes = trim((string) ($data['notes'] ?? ''));

            $transfer = Transfer::query()->create([
                'reference' => $this->references->next(),
                'from_city_id' => $fromCityId,
                'from_center_id' => $fromCenterId,
                'to_city_id' => $toCityId,
                'to_center_id' => $toCenterId,
                'status' => TransferStatus::Draft,
                'created_by' => $actor->id,
                'notes' => $notes === '' ? null : $notes,
            ]);

            $transfer->items()->createMany($assets->map(fn ($asset): array => ['asset_id' => $asset->id])->values()->all());

            $transfer->logActivity('inventory_transfer.created', ['count' => $assets->count()]);

            return $transfer;
        });
    }

    /**
     * Check both ends and return the source center, destination city and
     * destination center ids.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int|null, 1: int, 2: int|null}
     *
     * @throws InvalidAssetState
     */
    private function places(array $data, int $fromCityId): array
    {
        $toCityId = (int) ($data['to_city_id'] ?? 0);
        $fromCenterId = $this->idOrNull($data['from_center_id'] ?? null);
        $toCenterId = $this->idOrNull($data['to_center_id'] ?? null);

        if (! City::query()->whereKey($toCityId)->exists()) {
            throw InvalidAssetState::transferDestinationUnknown();
        }

        if ($toCenterId !== null) {
            $center = Center::query()->whereKey($toCenterId)->first(['id', 'city_id', 'is_active']);

            if ($center === null || (int) $center->city_id !== $toCityId) {
                throw InvalidAssetState::centerOutsideCity();
            }

            if (! $center->is_active) {
                throw InvalidAssetState::transferCenterInactive();
            }
        }

        if ($fromCenterId !== null && ! Center::query()->whereKey($fromCenterId)->where('city_id', $fromCityId)->exists()) {
            throw InvalidAssetState::centerOutsideCity();
        }

        if ($toCityId === $fromCityId && $toCenterId === $fromCenterId) {
            throw InvalidAssetState::transferSamePlace();
        }

        return [$fromCenterId, $toCityId, $toCenterId];
    }

    private function idOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
