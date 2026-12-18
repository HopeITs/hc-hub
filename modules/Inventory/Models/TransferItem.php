<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Carbon\CarbonImmutable;
use Database\Factories\Inventory\TransferItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\User;

/**
 * One asset on a transfer (contracts §2): waiting until `received_at` is set
 * by ReceiveTransferItem. It records no activity of its own; the transfer
 * Actions log one entry on the transfer and one on the asset.
 *
 * @property int $id
 * @property int $transfer_id
 * @property int $asset_id
 * @property CarbonImmutable|null $received_at
 * @property int|null $received_by
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['transfer_id', 'asset_id', 'received_at', 'received_by', 'note'])]
#[UseFactory(TransferItemFactory::class)]
class TransferItem extends Model
{
    /** @use HasFactory<TransferItemFactory> */
    use HasFactory;

    protected $table = 'inventory_transfer_items';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'received_at' => null,
        'received_by' => null,
        'note' => null,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'transfer_id' => 'integer',
            'asset_id' => 'integer',
            'received_by' => 'integer',
            'received_at' => 'immutable_datetime',
        ];
    }

    public function isReceived(): bool
    {
        return $this->received_at !== null;
    }

    /**
     * @return BelongsTo<Transfer, $this>
     */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * Items not received yet.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function waiting(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('received_at'));
    }
}
