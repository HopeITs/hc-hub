<?php

declare(strict_types=1);

namespace Modules\Hr\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\User;

/**
 * The days a contract works from effective_from on, until the next row.
 * weekdays null = no days of its own from that date: the day range and the
 * center's weekend apply again. Changed through ContractWorkPatterns only.
 *
 * @property int $id
 * @property int $contract_id
 * @property string|null $weekdays
 * @property CarbonImmutable $effective_from
 * @property int|null $contract_amendment_id
 * @property int|null $created_by
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['contract_id', 'weekdays', 'effective_from', 'contract_amendment_id', 'created_by', 'note'])]
class ContractWorkPattern extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Contract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /**
     * The amendment that set these days, when one did.
     *
     * @return BelongsTo<ContractAmendment, $this>
     */
    public function amendment(): BelongsTo
    {
        return $this->belongsTo(ContractAmendment::class, 'contract_amendment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return list<int>|null
     */
    public function days(): ?array
    {
        $days = Contract::parseWeekdays($this->weekdays);

        return $days === [] ? null : $days;
    }
}
