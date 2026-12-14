<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use Livewire\Component;
use Modules\Tracking\Livewire\Concerns\ReportTemplates\EditsTemplateSections;
use Modules\Tracking\Livewire\Concerns\ReportTemplates\ManagesTemplateFillers;
use Modules\Tracking\Livewire\Concerns\ReportTemplates\ManagesTemplateLines;
use Modules\Tracking\Livewire\Concerns\ReportTemplates\ManagesTemplateQuestions;
use Modules\Tracking\Livewire\Concerns\ReportTemplates\ManagesTemplateSettings;
use Modules\Tracking\Livewire\Concerns\ReportTemplates\ManagesTemplateTalk;
use Modules\Tracking\Livewire\Concerns\ReportTemplates\ShowsTemplateTabs;

/**
 * Stands in for report-templates/show, with the traits that page uses.
 *
 * The real page is a single-file Livewire component inside Blade, which
 * PHPStan cannot read, so without this class the traits are never analysed.
 * It declares the page's own members the traits read. Never instantiated.
 */
abstract class ReportTemplatesShowPageHost extends Component
{
    use EditsTemplateSections;
    use ManagesTemplateFillers;
    use ManagesTemplateLines;
    use ManagesTemplateQuestions;
    use ManagesTemplateSettings;
    use ManagesTemplateTalk;
    use ShowsTemplateTabs;

    public int $reportTemplateId;

    /**
     * The page's header facts, read by the preview tab.
     *
     * @return array{governorate: string|null, program: string|null, programManager: string|null, location: string|null, fillers: list<string>, mealOfficer: string|null}
     */
    public function templateFacts(): array
    {
        return ['governorate' => null, 'program' => null, 'programManager' => null, 'location' => null, 'fillers' => [], 'mealOfficer' => null];
    }
}
