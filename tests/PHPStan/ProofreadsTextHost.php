<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\MediaRequests\Livewire\Concerns\ProofreadsText;

/**
 * Stands in for the Media Requests pages that proofread a text field.
 *
 * The real pages are single-file Livewire components inside Blade, which
 * PHPStan cannot read, so without this class the trait is never analysed.
 * Never instantiated.
 */
abstract class ProofreadsTextHost extends Component
{
    use ProofreadsText;
}
