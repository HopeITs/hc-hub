<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Carbon\CarbonImmutable;
use Database\Factories\Inventory\AuditItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AuditResult;

/**
 * One asset on an audit's list (contracts §2, I14): snapshotted when the audit
 * starts, or added later as "found but not on the list" (`is_added`). `result`
 * is null until it is recorded. It records no activity of its own: the audit
 * logs its start and close, and CloseAudit logs each asset it changes.
 *
 * @property int $id
 * @property int $audit_id
 * @property int $asset_id
 * @property AuditResult|null $result
 * @property string|null $note
 * @property bool $is_added
 * @property int|null $checked_by
 * @property CarbonImmutable|null $checked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['audit_id', 'asset_id', 'result', 'note', 'is_added', 'checked_by', 'checked_at'])]
#[UseFactory(AuditItemFactory::class)]
class AuditItem extends Model
{
    /** @use HasFactory<AuditItemFactory> */
    use HasFactory;

    protected $table = 'inventory_audit_items';

    /**
     * Mirror the nullable columns and the database default so an item that
     * has not been round-tripped through the database still reports them.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'result' => null,
        'note' => null,
        'is_added' => false,
        'checked_by' => null,
        'checked_at' => null,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audit_id' => 'integer',
            'asset_id' => 'integer',
            'checked_by' => 'integer',
            'result' => AuditResult::class,
            'is_added' => 'boolean',
            'checked_at' => 'immutable_datetime',
        ];
    }

    /**
     * Whether a result was recorded.
     */
    public function isRecorded(): bool
    {
        return $this->result !== null;
    }

    /**
     * @return BelongsTo<Audit, $this>
     */
    public function audit(): BelongsTo
    {
        return $this->belongsTo(Audit::class);
    }

    /**
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function checkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
