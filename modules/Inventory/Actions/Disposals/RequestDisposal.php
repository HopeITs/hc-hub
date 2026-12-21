<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Disposals;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Disposal;

/**
 * Asks to take an asset out of the register: sold, scrapped or written off as
 * lost (contracts §5, §6.3, §6.6, I13). The asset must be in stock, broken or
 * missing, not on an open transfer and have no other pending request (the
 * asset row is locked first; `pending_marker` is the database guard). The
 * asset's status does NOT change: only DecideDisposal(approve) retires it.
 *
 * `$data` keys: `reason` (required, trimmed); for a sale `price` (above zero,
 * two decimals), `currency` (one of Asset::CURRENCIES) and exactly one of
 * `buyer_employee_id` (an HR employee, the id only) or `buyer_name`. Any of
 * these on a disposal or a loss is refused. Logs one `inventory_disposal.requested`
 * activity that notifies the approvers of the asset's city after commit.
 */
final class RequestDisposal
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidAssetState
     */
    public function handle(Asset $asset, DisposalType $type, array $data): Disposal
    {
        Gate::authorize('requestDisposal', $asset);

        $attributes = $this->attributes($type, $data);
        $actor = Auth::user();

        return DB::transaction(function () use ($asset, $type, $attributes, $actor): Disposal {
            $locked = Asset::query()->lockForUpdate()->findOrFail($asset->id);

            if (! in_array($locked->status, Disposal::REQUESTABLE_STATUSES, true)) {
                throw InvalidAssetState::disposalStatusNotAllowed();
            }

            if ($locked->isOnOpenTransfer()) {
                throw InvalidAssetState::disposalOnOpenTransfer();
            }

            if (Disposal::query()->where('asset_id', $locked->id)->where('status', DisposalStatus::Pending->value)->exists()) {
                throw InvalidAssetState::disposalAlreadyPending();
            }

            $disposal = Disposal::query()->create([
                ...$attributes,
                'asset_id' => $locked->id,
                'type' => $type,
                'status' => DisposalStatus::Pending,
                'requested_by' => (int) $actor?->getKey(),
                'pending_marker' => Disposal::PENDING,
            ]);

            $disposal->setRelation('asset', $locked);

            return $disposal;
        });
    }

    /**
     * The checked, normalised columns of the request.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws InvalidAssetState
     */
    private function attributes(DisposalType $type, array $data): array
    {
        $reason = trim((string) ($data['reason'] ?? ''));

        if ($reason === '') {
            throw InvalidAssetState::disposalReasonRequired();
        }

        $price = $this->text($data['price'] ?? null);
        $currency = $this->text($data['currency'] ?? null);
        $buyerEmployeeId = $this->text($data['buyer_employee_id'] ?? null);
        $buyerName = $this->text($data['buyer_name'] ?? null);

        if ($type !== DisposalType::Sold) {
            if ($price !== null || $currency !== null || $buyerEmployeeId !== null || $buyerName !== null) {
                throw InvalidAssetState::disposalSaleFieldsNotAllowed();
            }

            return ['reason' => $reason];
        }

        if ($price === null || preg_match('/^\d{1,10}(\.\d{1,2})?$/', $price) !== 1 || (float) $price <= 0) {
            throw InvalidAssetState::disposalPriceInvalid();
        }

        $currency = $currency === null ? null : mb_strtoupper($currency);

        if ($currency === null || ! in_array($currency, Asset::CURRENCIES, true)) {
            throw InvalidAssetState::disposalCurrencyInvalid();
        }

        if (($buyerEmployeeId === null) === ($buyerName === null)) {
            throw InvalidAssetState::disposalBuyerInvalid();
        }

        if ($buyerEmployeeId !== null && (! ctype_digit($buyerEmployeeId) || ! Employee::query()->whereKey((int) $buyerEmployeeId)->exists())) {
            throw InvalidAssetState::disposalBuyerUnavailable();
        }

        return [
            'reason' => $reason,
            'price' => number_format((float) $price, 2, '.', ''),
            'currency' => $currency,
            'buyer_employee_id' => $buyerEmployeeId === null ? null : (int) $buyerEmployeeId,
            'buyer_name' => $buyerName,
        ];
    }

    /**
     * A trimmed scalar, or null when there is nothing in it.
     */
    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
