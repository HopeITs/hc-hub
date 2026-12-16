<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Assets;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Support\AssetTagGenerator;

/**
 * Registers a new asset (contracts §5): in stock, in the IT store of its city
 * (§6.2), with a generated tag that never changes. Status and holder columns
 * are never read from $data. Whether a category needs a serial number is the
 * form's rule (I06), not this Action's: the importer meets rows without one.
 */
final class CreateAsset
{
    /**
     * The keys read from $data; anything else is ignored.
     */
    public const array FIELDS = [
        'category_id', 'brand', 'model', 'serial_number', 'condition', 'city_id', 'center_id', 'program_id',
        'specs', 'purchased_at', 'entered_at', 'invoice_number', 'purchase_price', 'currency', 'notes',
        'legacy_source', 'legacy_row', 'holder_label',
    ];

    public function __construct(private readonly AssetTagGenerator $tags) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data): Asset
    {
        Gate::authorize('create', [Asset::class, isset($data['city_id']) ? (int) $data['city_id'] : null]);

        return DB::transaction(function () use ($data): Asset {
            $city = City::query()->findOrFail((int) $data['city_id']);
            $program = isset($data['program_id']) ? Program::query()->findOrFail((int) $data['program_id']) : null;
            $centerId = isset($data['center_id']) ? (int) $data['center_id'] : null;

            if ($centerId !== null && ! Center::query()->whereKey($centerId)->where('city_id', $city->id)->exists()) {
                throw InvalidAssetState::centerOutsideCity();
            }

            Asset::ensureSerialIsFree(Asset::normalizeSerial(self::stringOrNull($data['serial_number'] ?? null)));

            return Asset::query()->create([
                ...Arr::only($data, self::FIELDS),
                'asset_tag' => $this->tags->next($city, $program),
                'city_id' => $city->id,
                'center_id' => $centerId,
                'program_id' => $program?->id,
                'status' => AssetStatus::InStock,
                'holder_type' => HolderType::Store,
                'employee_id' => null,
                'department_id' => null,
            ]);
        });
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
