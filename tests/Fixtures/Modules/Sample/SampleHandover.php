<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Sample;

use App\Support\Modules\Contracts\HandoverSource;

/**
 * One piece of the sample module's work, held by every employee.
 */
final class SampleHandover implements HandoverSource
{
    /**
     * @return list<array{kind: string, label: string, url: string}>
     */
    public function openWorkFor(int $employeeId): array
    {
        return [['kind' => 'Sample', 'label' => 'Sample work of '.$employeeId, 'url' => url('/sample')]];
    }
}
