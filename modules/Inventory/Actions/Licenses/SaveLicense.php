<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Licenses;

use App\Notifications\ActivityRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Exceptions\InvalidLicenseData;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\License;
use Modules\Inventory\Support\AssetAccess;

/**
 * Creates or edits a software licence (I16): the one writer of the register's
 * licences, used by the page and by the importer. The key is required on
 * create; on edit an absent or empty `license_key` keeps the stored key and a
 * filled one replaces it, logged as "key replaced" with no value. The user is
 * an employee or a label, never both; the device must be in the licence's
 * city; a user scoped to some cities cannot save a licence with no city or in
 * another city. There is no delete: a licence expires. No message or log line
 * ever carries a key.
 */
final class SaveLicense
{
    /**
     * The keys read from $data; anything else is ignored. On create an absent
     * key is null; on edit an absent key is left as it is.
     */
    public const array FIELDS = [
        'product', 'type', 'license_key', 'expires_at', 'program_id', 'city_id', 'employee_id', 'asset_id',
        'holder_label', 'is_needed', 'notes',
    ];

    public function __construct(private readonly AssetAccess $access, private readonly ActivityRecorder $activity) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidLicenseData
     */
    public function handle(User $actor, array $data, ?License $license = null): License
    {
        $guard = Gate::forUser($actor);
        $cityId = array_key_exists('city_id', $data) ? $this->idOrNull($data['city_id']) : $license?->city_id;

        if ($license === null) {
            $guard->authorize('create', [License::class, $cityId]);
        } else {
            $guard->authorize('update', $license);

            if (array_key_exists('city_id', $data) && $cityId !== $license->city_id) {
                $guard->authorize('create', [License::class, $cityId]);
            }
        }

        // A licence with no city belongs to nobody in particular: only a user scoped to every city may keep one.
        $guard->allowIf($cityId !== null || $this->access->cityIds($actor, 'inventory.licenses.manage') === null);

        return DB::transaction(fn (): License => $this->save($data, $license));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function save(array $data, ?License $license): License
    {
        $locked = $license === null ? new License : License::query()->lockForUpdate()->findOrFail($license->id);
        $has = fn (string $key): bool => $license === null || array_key_exists($key, $data);
        $attributes = [];

        if ($has('product')) {
            $product = $this->textOrNull($data['product'] ?? null);

            if ($product === null) {
                throw InvalidLicenseData::productMissing();
            }

            $attributes['product'] = $product;
        }

        $key = trim((string) ($data['license_key'] ?? ''));

        if ($key === '' && $license === null) {
            throw InvalidLicenseData::keyMissing();
        }

        if ($key !== '') {
            $attributes['license_key'] = $key;
        }

        foreach (['type', 'notes'] as $field) {
            if ($has($field)) {
                $attributes[$field] = $this->textOrNull($data[$field] ?? null);
            }
        }

        if ($has('expires_at')) {
            $date = $this->textOrNull($data['expires_at'] ?? null);
            $attributes['expires_at'] = $date === null ? null : CarbonImmutable::parse($date)->toDateString();
        }

        if ($has('is_needed')) {
            $attributes['is_needed'] = (bool) ($data['is_needed'] ?? true);
        }

        if ($has('program_id')) {
            $programId = $this->idOrNull($data['program_id'] ?? null);
            $attributes['program_id'] = $programId === null ? null : Program::query()->findOrFail($programId)->id;
        }

        $cityId = $has('city_id') ? $this->idOrNull($data['city_id'] ?? null) : $locked->city_id;

        if ($has('city_id')) {
            $attributes['city_id'] = $cityId === null ? null : City::query()->findOrFail($cityId)->id;
        }

        if ($has('employee_id') || $has('holder_label')) {
            $employeeId = $has('employee_id') ? $this->idOrNull($data['employee_id'] ?? null) : $locked->employee_id;
            $label = $has('holder_label') ? $this->textOrNull($data['holder_label'] ?? null) : $locked->holder_label;

            if ($employeeId !== null && $label !== null) {
                throw InvalidLicenseData::holderBoth();
            }

            if ($employeeId !== null && ! Employee::query()->whereKey($employeeId)->exists()) {
                throw InvalidLicenseData::unknownEmployee();
            }

            $attributes['employee_id'] = $employeeId;
            $attributes['holder_label'] = $label;
        }

        if ($has('asset_id') || $has('city_id')) {
            $assetId = $has('asset_id') ? $this->idOrNull($data['asset_id'] ?? null) : $locked->asset_id;

            if ($assetId !== null) {
                $assetCity = Asset::query()->whereKey($assetId)->first(['id', 'city_id']);

                if ($assetCity === null) {
                    throw InvalidLicenseData::unknownAsset();
                }

                if ($assetCity->city_id !== $cityId) {
                    throw InvalidLicenseData::assetOutsideCity();
                }
            }

            $attributes['asset_id'] = $assetId;
        }

        $replacesKey = $locked->exists && array_key_exists('license_key', $attributes);

        $locked->fill($attributes)->save();

        if ($replacesKey) {
            $this->activity->record($locked, 'inventory_license.key_replaced', notify: false);
        }

        return $locked;
    }

    private function idOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private function textOrNull(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
