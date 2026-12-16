<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Assets;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inventory\Models\Asset;

/**
 * Edits an asset's description (contracts §5). Only FIELDS are written:
 * status, the holder columns, city, center and tag belong to their own
 * Actions (§6.5, §6.7) and are ignored here even when present.
 */
final class UpdateAsset
{
    /**
     * The keys read from $data; anything else is ignored.
     */
    public const array FIELDS = [
        'category_id', 'brand', 'model', 'serial_number', 'condition', 'program_id', 'specs',
        'purchased_at', 'entered_at', 'invoice_number', 'purchase_price', 'currency', 'notes',
    ];

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Asset $asset, array $data): Asset
    {
        Gate::authorize('update', $asset);

        return DB::transaction(function () use ($asset, $data): Asset {
            $locked = Asset::query()->lockForUpdate()->findOrFail($asset->id);
            $attributes = Arr::only($data, self::FIELDS);

            if (array_key_exists('serial_number', $attributes)) {
                $serial = is_scalar($attributes['serial_number']) ? (string) $attributes['serial_number'] : null;
                Asset::ensureSerialIsFree(Asset::normalizeSerial($serial), $locked->id);
            }

            $locked->fill($attributes)->save();

            return $locked;
        });
    }
}
