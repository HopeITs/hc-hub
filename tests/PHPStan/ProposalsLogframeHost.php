<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Tracking\Livewire\Concerns\Proposals\CopiesProgramFramework;
use Modules\Tracking\Livewire\Concerns\Proposals\EditsCentreTargets;
use Modules\Tracking\Livewire\Concerns\Proposals\ManagesFrameworkBoard;
use Modules\Tracking\Livewire\Concerns\Proposals\ManagesProposalRisks;
use Modules\Tracking\Livewire\Concerns\Proposals\ReadsProposalFramework;
use Modules\Tracking\Livewire\Concerns\Results\BuildsResultsFramework;
use Modules\Tracking\Livewire\Concerns\Results\BuildsResultsTree;
use Modules\Tracking\Livewire\Concerns\Results\ManagesResultForm;

/**
 * Stands in for the proposals logframe component, with every trait it uses.
 *
 * The real component is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the proposal framework traits
 * are never analysed. It declares the component's own members the traits
 * read. Never instantiated.
 */
abstract class ProposalsLogframeHost extends Component
{
    use BuildsResultsFramework;
    use BuildsResultsTree;
    use CopiesProgramFramework;
    use EditsCentreTargets;
    use ManagesFrameworkBoard;
    use ManagesProposalRisks {
        attachRisks as attachLibraryRisks;
        detachRisk as detachLibraryRisk;
    }
    use ManagesResultForm;
    use ReadsProposalFramework;

    public int $proposalId;
}
