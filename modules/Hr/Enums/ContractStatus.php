<?php

declare(strict_types=1);

namespace Modules\Hr\Enums;

use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Support\Status\HasStatusTone;
use Modules\Hr\Support\Status\StatusTone;

/**
 * A contract's state as the lists show it. Derived from the type, the active
 * flag and the dates, in the order ContractsTable has always used.
 */
enum ContractStatus: string implements HasStatusTone
{
    case Draft = 'draft';
    case Terminated = 'terminated';
    /** Running, with a termination recorded for a later date (R2-3b). */
    case Ending = 'ending';
    case Active = 'active';
    case Expired = 'expired';
    case Inactive = 'inactive';

    public static function for(Contract $contract): self
    {
        return match (true) {
            (int) $contract->type === ContractTypeEnum::Draft->value => self::Draft,
            $contract->hasPendingTermination() && (bool) $contract->is_active => self::Ending,
            $contract->isTerminated() => self::Terminated,
            (bool) $contract->is_active => self::Active,
            $contract->end_date !== null && $contract->end_date->isPast() => self::Expired,
            default => self::Inactive,
        };
    }

    public function tone(): StatusTone
    {
        return match ($this) {
            self::Draft => StatusTone::Attn,
            self::Terminated => StatusTone::Stop,
            self::Ending => StatusTone::Attn,
            self::Active => StatusTone::Done,
            self::Expired => StatusTone::Stop,
            self::Inactive => StatusTone::Wait,
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Draft => 'pen',
            self::Terminated => 'x',
            self::Ending => 'calendar-x',
            self::Active => 'check',
            self::Expired => 'calendar-x',
            self::Inactive => 'pause',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => ContractTypeEnum::getLocalizedName(ContractTypeEnum::Draft->value)['value'],
            self::Terminated => __('hr_contracts.status.terminated'),
            self::Ending => __('hr_contracts.status.ending'),
            self::Active => __('hr_contracts.status.active'),
            self::Expired => __('hr_contracts.status.expired'),
            self::Inactive => __('hr_contracts.status.inactive'),
        };
    }

    /**
     * The words for this contract: "Active — ends on 15-12-2026" for a
     * pending termination, the plain label otherwise.
     */
    public static function labelFor(Contract $contract): string
    {
        $status = self::for($contract);

        return $status === self::Ending
            ? __('hr_contracts.status.ending_on', ['date' => $contract->terminated_at->format('d-m-Y')])
            : $status->label();
    }
}
