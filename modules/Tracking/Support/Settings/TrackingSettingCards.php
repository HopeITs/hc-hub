<?php

declare(strict_types=1);

namespace Modules\Tracking\Support\Settings;

use App\Support\Modules\Contracts\SettingCardSource;
use Modules\Core\Models\User;
use Modules\Tracking\Models\ProgramTemplate;
use Modules\Tracking\Models\RiskLibrary;

/**
 * Tracking's organisation settings as cards of the one Settings place
 * (hub navigation D21). Each card's rule is its page's own route rule; the
 * narrative questions open on the report templates library's bank tab, so
 * that card also needs the library's rule.
 */
final class TrackingSettingCards implements SettingCardSource
{
    public function heading(): string
    {
        return 'settings_hub.headings.tracking';
    }

    public function cards(): array
    {
        return [
            ['key' => 'tracking-sectors', 'route' => 'admin.sectors.index', 'parameters' => [], 'title' => 'navigation.sectors', 'lead' => 'settings_hub.leads.tracking-sectors', 'icon' => 'nav-tags', 'allows' => fn (User $user): bool => $user->can('sectors.view')],
            ['key' => 'tracking-risk-library', 'route' => 'admin.risk-library.index', 'parameters' => [], 'title' => 'navigation.risk_library', 'lead' => 'settings_hub.leads.tracking-risk-library', 'icon' => 'nav-siren', 'allows' => fn (User $user): bool => $user->can('viewAny', RiskLibrary::class)],
            ['key' => 'tracking-evidence-types', 'route' => 'admin.evidence-types.index', 'parameters' => [], 'title' => 'navigation.evidence_types', 'lead' => 'settings_hub.leads.tracking-evidence-types', 'icon' => 'nav-paperclip', 'allows' => fn (User $user): bool => $user->can('evidence-types.manage')],
            ['key' => 'tracking-narrative-questions', 'route' => 'admin.narrative-questions.index', 'parameters' => [], 'title' => 'navigation.narrative_questions', 'lead' => 'settings_hub.leads.tracking-narrative-questions', 'icon' => 'nav-message-circle-question-mark', 'allows' => fn (User $user): bool => $user->can('narrative-questions.manage') && $user->can('viewAny', ProgramTemplate::class)],
        ];
    }
}
