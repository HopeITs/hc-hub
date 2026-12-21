<?php

declare(strict_types=1);

namespace Modules\Inventory\Exceptions;

use DomainException;

/**
 * A SIM line or plan write was refused by a rule of the register (I15): the
 * message is translated and `field` names the form field it belongs to
 * (number, plan_id, center_id, holder, operator, name), so a page shows it
 * under that field and the importer can report it against the row.
 */
final class InvalidSimData extends DomainException
{
    public function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function notAMobileNumber(): self
    {
        return new self(__('inventory.sims.errors.not_a_mobile_number'), 'number');
    }

    public static function duplicateNumber(): self
    {
        return new self(__('inventory.sims.errors.duplicate_number'), 'number');
    }

    public static function holderBoth(): self
    {
        return new self(__('inventory.sims.errors.holder_both'), 'holder');
    }

    public static function unknownEmployee(): self
    {
        return new self(__('inventory.sims.errors.unknown_employee'), 'employee_id');
    }

    public static function planOfAnotherOperator(): self
    {
        return new self(__('inventory.sims.errors.plan_other_operator'), 'plan_id');
    }

    public static function planInactive(): self
    {
        return new self(__('inventory.sims.errors.plan_inactive'), 'plan_id');
    }

    public static function centerOutsideCity(): self
    {
        return new self(__('inventory.sims.errors.center_outside_city'), 'center_id');
    }

    public static function unknownOperator(): self
    {
        return new self(__('inventory.sims.errors.unknown_operator'), 'operator');
    }

    public static function duplicatePlan(): self
    {
        return new self(__('inventory.sims.errors.duplicate_plan'), 'name');
    }

    public static function planInUse(): self
    {
        return new self(__('inventory.sims.errors.plan_in_use'), 'operator');
    }
}
