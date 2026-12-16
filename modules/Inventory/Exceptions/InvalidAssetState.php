<?php

declare(strict_types=1);

namespace Modules\Inventory\Exceptions;

use DomainException;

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
}
