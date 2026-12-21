<?php

declare(strict_types=1);

namespace Modules\Inventory\Policies;

use Modules\Core\Models\User;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\AssetAccess;

/**
 * Who may do what to a transfer (contracts §4). The source side (the city
 * the assets leave) creates, edits, sends and cancels; the destination side
 * receives and closes; both see it. Each asks AssetAccess whether the user
 * holds `inventory.transfer` in that city, as AssetPolicy::transfer does.
 */
class TransferPolicy
{
    private const string Permission = 'inventory.transfer';

    public function __construct(private readonly AssetAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->allowsSomewhere($user, self::Permission);
    }

    public function view(User $user, Transfer $transfer): bool
    {
        return $this->access->allows($user, self::Permission, $transfer->from_city_id)
            || $this->access->allows($user, self::Permission, $transfer->to_city_id);
    }

    /**
     * Start a transfer out of $fromCityId; without a city, out of any city
     * the user holds `inventory.transfer` in.
     */
    public function create(User $user, ?int $fromCityId = null): bool
    {
        return $fromCityId === null
            ? $this->access->allowsSomewhere($user, self::Permission)
            : $this->access->allows($user, self::Permission, $fromCityId);
    }

    public function update(User $user, Transfer $transfer): bool
    {
        return $this->fromSide($user, $transfer);
    }

    public function send(User $user, Transfer $transfer): bool
    {
        return $this->fromSide($user, $transfer);
    }

    public function cancel(User $user, Transfer $transfer): bool
    {
        return $this->fromSide($user, $transfer);
    }

    public function receive(User $user, Transfer $transfer): bool
    {
        return $this->toSide($user, $transfer);
    }

    public function close(User $user, Transfer $transfer): bool
    {
        return $this->toSide($user, $transfer);
    }

    private function fromSide(User $user, Transfer $transfer): bool
    {
        return $this->access->allows($user, self::Permission, $transfer->from_city_id);
    }

    private function toSide(User $user, Transfer $transfer): bool
    {
        return $this->access->allows($user, self::Permission, $transfer->to_city_id);
    }
}
