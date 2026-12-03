<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Relations to HR employees without importing Modules\Hr (this module may
 * depend on Core and app/ only). The class is resolved through the 'employee'
 * morph-map key, which HR's model owns.
 */
trait BelongsToEmployees
{
    /**
     * @return BelongsTo<Model, $this>
     */
    protected function belongsToEmployee(string $foreignKey): BelongsTo
    {
        /** @var class-string<Model> $employee */
        $employee = Relation::getMorphedModel('employee');

        return $this->belongsTo($employee, $foreignKey);
    }
}
