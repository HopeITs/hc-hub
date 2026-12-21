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

    /**
     * The other asset is in a city the actor cannot see: no tag, no link.
     */
    public static function duplicateSerialHidden(): self
    {
        return new self(__('inventory.errors.duplicate_serial_hidden'));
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
     * A transfer needs at least one asset.
     */
    public static function transferNoAssets(): self
    {
        return new self(__('inventory.errors.transfer_no_assets'));
    }

    /**
     * One of the chosen assets does not exist.
     */
    public static function transferUnknownAsset(): self
    {
        return new self(__('inventory.errors.transfer_unknown_asset'));
    }

    /**
     * The asset is not in the source city (or center) of the transfer.
     */
    public static function transferAssetOutsideSource(string $tag): self
    {
        return new self(__('inventory.errors.transfer_asset_outside_source', ['tag' => $tag]));
    }

    /**
     * Only an asset in stock goes on a transfer (§6.3).
     */
    public static function transferAssetNotInStock(string $tag): self
    {
        return new self(__('inventory.errors.transfer_asset_not_in_stock', ['tag' => $tag]));
    }

    /**
     * The asset has an open custody.
     */
    public static function transferAssetHandedOver(string $tag): self
    {
        return new self(__('inventory.errors.transfer_asset_handed_over', ['tag' => $tag]));
    }

    /**
     * The asset is already on a draft or an in-transit transfer.
     */
    public static function transferAssetOnTransfer(string $tag): self
    {
        return new self(__('inventory.errors.transfer_asset_on_transfer', ['tag' => $tag]));
    }

    /**
     * The asset changed while the draft waited, so it can no longer be sent.
     */
    public static function transferAssetNotSendable(string $tag): self
    {
        return new self(__('inventory.errors.transfer_asset_not_sendable', ['tag' => $tag]));
    }

    /**
     * The asset left the stock while it was on its way.
     */
    public static function transferAssetChanged(string $tag): self
    {
        return new self(__('inventory.errors.transfer_asset_changed', ['tag' => $tag]));
    }

    /**
     * The destination city does not exist.
     */
    public static function transferDestinationUnknown(): self
    {
        return new self(__('inventory.errors.transfer_destination_unknown'));
    }

    /**
     * The destination center is not active.
     */
    public static function transferCenterInactive(): self
    {
        return new self(__('inventory.errors.transfer_center_inactive'));
    }

    /**
     * Source and destination are the same place.
     */
    public static function transferSamePlace(): self
    {
        return new self(__('inventory.errors.transfer_same_place'));
    }

    /**
     * Only a draft is edited, sent or cancelled.
     */
    public static function transferNotDraft(): self
    {
        return new self(__('inventory.errors.transfer_not_draft'));
    }

    /**
     * Only an in-transit transfer is received or closed.
     */
    public static function transferNotInTransit(): self
    {
        return new self(__('inventory.errors.transfer_not_in_transit'));
    }

    /**
     * A draft without assets is not sent.
     */
    public static function transferEmpty(): self
    {
        return new self(__('inventory.errors.transfer_empty'));
    }

    /**
     * The asset is not an item of this transfer.
     */
    public static function transferItemMissing(): self
    {
        return new self(__('inventory.errors.transfer_item_missing'));
    }

    /**
     * Closing a transfer needs a note.
     */
    public static function transferCloseNoteRequired(): self
    {
        return new self(__('inventory.errors.transfer_close_note_required'));
    }

    /**
     * The city (or center) already has an open audit that overlaps this one.
     */
    public static function auditAlreadyOpen(): self
    {
        return new self(__('inventory.errors.audit_already_open'));
    }

    /**
     * A closed audit is immutable.
     */
    public static function auditClosed(): self
    {
        return new self(__('inventory.errors.audit_closed'));
    }

    /**
     * The asset is not an item of this audit.
     */
    public static function notOnAudit(): self
    {
        return new self(__('inventory.errors.not_on_audit'));
    }

    /**
     * The asset to add does not exist, is not visible to the user or is sold / disposed.
     */
    public static function auditAssetUnavailable(): self
    {
        return new self(__('inventory.errors.audit_asset_unavailable'));
    }

    /**
     * The asset is already on the audit's list.
     */
    public static function alreadyOnAudit(): self
    {
        return new self(__('inventory.errors.already_on_audit'));
    }

    /**
     * Items without a result block the close unless the rest is marked missing.
     */
    public static function auditHasUnrecorded(int $count): self
    {
        return new self(__('inventory.errors.audit_has_unrecorded', ['count' => $count]));
    }

    /**
     * A disposal is requested only for an asset in stock, broken or missing (§6.3).
     */
    public static function disposalStatusNotAllowed(): self
    {
        return new self(__('inventory.errors.disposal_status_not_allowed'));
    }

    /**
     * The asset is on an open transfer, so it cannot leave the register.
     */
    public static function disposalOnOpenTransfer(): self
    {
        return new self(__('inventory.errors.disposal_on_open_transfer'));
    }

    /**
     * The asset already has a pending disposal request.
     */
    public static function disposalAlreadyPending(): self
    {
        return new self(__('inventory.errors.disposal_already_pending'));
    }

    public static function disposalReasonRequired(): self
    {
        return new self(__('inventory.errors.disposal_reason_required'));
    }

    /**
     * A sale needs a price above zero with at most two decimals.
     */
    public static function disposalPriceInvalid(): self
    {
        return new self(__('inventory.errors.disposal_price_invalid'));
    }

    public static function disposalCurrencyInvalid(): self
    {
        return new self(__('inventory.errors.disposal_currency_invalid'));
    }

    /**
     * A sale names exactly one buyer: an employee or a name.
     */
    public static function disposalBuyerInvalid(): self
    {
        return new self(__('inventory.errors.disposal_buyer_invalid'));
    }

    /**
     * The chosen buyer employee does not exist.
     */
    public static function disposalBuyerUnavailable(): self
    {
        return new self(__('inventory.errors.disposal_buyer_unavailable'));
    }

    /**
     * Only a sale carries a price, a currency and a buyer.
     */
    public static function disposalSaleFieldsNotAllowed(): self
    {
        return new self(__('inventory.errors.disposal_sale_fields_not_allowed'));
    }

    /**
     * The request was already decided: it cannot be decided again or edited (§6.6).
     */
    public static function disposalDecided(): self
    {
        return new self(__('inventory.errors.disposal_decided'));
    }

    /**
     * A rejection explains itself.
     */
    public static function disposalNoteRequired(): self
    {
        return new self(__('inventory.errors.disposal_note_required'));
    }

    /**
     * A disposal request is never deleted.
     */
    public static function disposalNotDeletable(): self
    {
        return new self(__('inventory.errors.disposal_not_deletable'));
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
