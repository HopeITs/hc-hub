<?php

declare(strict_types=1);

namespace Modules\Inventory\Exceptions;

use DomainException;

/**
 * A licence write or key reveal was refused by a rule of the register (I16):
 * the message is translated and `field` names the form field it belongs to
 * (product, license_key, holder, employee_id, asset_id, program_id, ...), so a
 * page shows it under that field and the importer can report it against the
 * row. No message ever carries a key or any other value.
 */
final class InvalidLicenseData extends DomainException
{
    public function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function productMissing(): self
    {
        return new self(__('inventory.licenses.errors.product_missing'), 'product');
    }

    public static function keyMissing(): self
    {
        return new self(__('inventory.licenses.errors.key_missing'), 'license_key');
    }

    public static function holderBoth(): self
    {
        return new self(__('inventory.licenses.errors.holder_both'), 'holder');
    }

    public static function unknownEmployee(): self
    {
        return new self(__('inventory.licenses.errors.unknown_employee'), 'employee_id');
    }

    public static function unknownAsset(): self
    {
        return new self(__('inventory.licenses.errors.unknown_asset'), 'asset_id');
    }

    public static function assetOutsideCity(): self
    {
        return new self(__('inventory.licenses.errors.asset_outside_city'), 'asset_id');
    }
}
