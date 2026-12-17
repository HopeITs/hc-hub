<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Licenses;

use App\Notifications\ActivityRecorder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\User;
use Modules\Inventory\Models\License;

/**
 * Lets one licence key leave the database on purpose (I16, D3): authorised by
 * LicensePolicy::viewKey, limited to 10 reveals per user per 10 minutes, and
 * logged as "key revealed by X" with no value. Returns the decrypted key to
 * the caller, which must hand it straight to the browser and never keep it.
 */
final class RevealLicenseKey
{
    public const int MaxAttempts = 10;

    public const int WindowSeconds = 600;

    public function __construct(private readonly ActivityRecorder $activity) {}

    /**
     * @throws ValidationException when the user has revealed too many keys lately
     */
    public function handle(User $actor, License $license): string
    {
        Gate::forUser($actor)->authorize('viewKey', $license);

        $bucket = 'inventory-license-reveal:'.$actor->getKey();

        if (RateLimiter::tooManyAttempts($bucket, self::MaxAttempts)) {
            throw ValidationException::withMessages([
                'license_key' => __('inventory.licenses.errors.too_many_reveals', ['minutes' => (int) ceil(RateLimiter::availableIn($bucket) / 60)]),
            ]);
        }

        RateLimiter::hit($bucket, self::WindowSeconds);

        $this->activity->record($license, 'inventory_license.key_revealed', notify: false);

        return (string) $license->license_key;
    }
}
