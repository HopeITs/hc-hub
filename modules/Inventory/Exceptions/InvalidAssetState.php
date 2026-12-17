<?php

declare(strict_types=1);

namespace Modules\Inventory\Exceptions;

use DomainException;
use Modules\Inventory\Enums\AssetStatus;

/**
 * An asset write was refused by a rule of the register (contracts §5): the
 * message is translated, so a page shows it as a validation error. When the
 * refusal is about another asset (a serial number already in use), its id is
 * kept so the page can link to it.
 */
final class InvalidAssetState extends DomainException
{
    public function __construct(string $message, public readonly ?int $existingAssetId = null)
    {
        parent::__construct($message);
    }

    public static function programWithoutCode(): self
    {
        return new self(__('inventory.errors.program_without_code'));
    }

    public static function cityWithoutCode(): self
    {
        return new self(__('inventory.errors.city_without_code'));
    }

    public static function tagTooLong(): self
    {
        return new self(__('inventory.errors.tag_too_long'));
    }

    public static function duplicateSerial(int $existingAssetId, string $existingTag): self
    {
        return new self(__('inventory.errors.duplicate_serial', ['tag' => $existingTag]), $existingAssetId);
    }

    public static function centerOutsideCity(): self
    {
        return new self(__('inventory.errors.center_outside_city'));
    }

    /**
     * Only an asset in stock, with no open custody, is handed over (§6.3).
     */
    public static function notAssignable(): self
    {
        return new self(__('inventory.errors.not_assignable'));
    }

    /**
     * The asset is on a transfer in transit (§6.4).
     */
    public static function inTransit(): self
    {
        return new self(__('inventory.errors.in_transit'));
    }

    /**
     * An asset goes back to the store by being returned, not assigned.
     */
    public static function storeIsNotAHolder(): self
    {
        return new self(__('inventory.errors.store_not_a_holder'));
    }

    /**
     * The chosen employee, center or department does not exist or is inactive.
     */
    public static function holderUnavailable(): self
    {
        return new self(__('inventory.errors.holder_unavailable'));
    }

    /**
     * The chosen employee or center is in another city than the asset.
     */
    public static function holderOutsideCity(): self
    {
        return new self(__('inventory.errors.holder_outside_city'));
    }

    /**
     * The custody was already returned.
     */
    public static function custodyClosed(): self
    {
        return new self(__('inventory.errors.custody_closed'));
    }

    /**
     * Only an asset returned in poor condition is marked broken (D7).
     */
    public static function markBrokenNeedsPoor(): self
    {
        return new self(__('inventory.errors.mark_broken_needs_poor'));
    }

    /**
     * ReportAssetCondition does not move an asset from $from to $to.
     */
    public static function statusChangeNotAllowed(AssetStatus $from, AssetStatus $to): self
    {
        return new self(__('inventory.errors.status_change_not_allowed', ['from' => $from->label(), 'to' => $to->label()]));
    }

    /**
     * The device picked for an HR checklist line is not on offer for it: it
     * is in another city, not in stock, or the actor may not hand it over.
     */
    public static function checklistDeviceUnavailable(): self
    {
        return new self(__('inventory.errors.checklist_device_unavailable'));
    }

    /**
     * An HR checklist line is received back, but the receiver may not take
     * its device back into the register.
     */
    public static function takeBackNeedsInventoryRight(): self
    {
        return new self(__('inventory.errors.take_back_needs_inventory_right'));
    }
}
