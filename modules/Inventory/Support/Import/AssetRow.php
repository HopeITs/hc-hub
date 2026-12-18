<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Import;

use Carbon\CarbonImmutable;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Enums\HolderType;

/**
 * One sheet row of an asset tab, understood but not written yet: the
 * CreateAsset data, the status it should end in, the custody to open (if
 * any), its past holders, the tagged note lines it adds, the disposal it
 * records, and what is wrong with it. Problems name the canonical field and
 * a reason code (AssetImportReport::Reasons), never a cell's text.
 */
final readonly class AssetRow
{
    /**
     * @param  array<string, mixed>  $data  CreateAsset data, without the legacy keys and the holder label
     * @param  list<int>  $pastHolders  employees who held the asset before (closed custodies)
     * @param  int  $pastUnmatched  past holders no single employee matches (kept in $notes)
     * @param  list<string>  $notes  "[Tab] …" lines the row adds to the asset's notes
     * @param  DisposalType|null  $disposal  the disposal a sold or disposed row records
     * @param  array<string, mixed>|null  $sale  RequestDisposal data of a complete sale or disposal row
     * @param  string|null  $saleMissing  the first sale field (buyer, price, currency) a Sold row lacks
     * @param  list<array{field: string, reason: string}>  $review  why the row is not imported
     * @param  list<array{field: string, reason: string}>  $notices  imported anyway, but IT should know
     */
    public function __construct(
        public ?string $serial,
        public array $data,
        public ?AssetStatus $status,
        public AssetCondition $condition,
        public ?HolderType $holderType,
        public ?int $holderId,
        public ?string $holderLabel,
        public string $holderText,
        public ?CarbonImmutable $handedAt,
        public bool $deferred,
        public bool $unmatchedHolder,
        public array $pastHolders,
        public int $pastUnmatched,
        public array $notes,
        public ?DisposalType $disposal,
        public ?array $sale,
        public ?string $saleMissing,
        public array $review,
        public array $notices,
    ) {}

    /**
     * The city tab's own notes cell.
     */
    public function ownNotes(): ?string
    {
        $notes = $this->data['notes'] ?? null;

        return is_string($notes) ? $notes : null;
    }

    /**
     * The city the row places a new asset in.
     */
    public function cityId(): ?int
    {
        $cityId = $this->data['city_id'] ?? null;

        return is_int($cityId) ? $cityId : null;
    }

    /**
     * The center the row places a new asset in.
     */
    public function centerId(): ?int
    {
        $centerId = $this->data['center_id'] ?? null;

        return is_int($centerId) ? $centerId : null;
    }

    public function needsReview(): bool
    {
        return $this->review !== [];
    }
}
