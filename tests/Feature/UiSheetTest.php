<?php

use App\Enums\StatusTone;
use App\Http\Controllers\UiSheetController;
use Illuminate\Support\Facades\Blade;
use Modules\Core\Models\User;
use Modules\Tracking\Enums\ProposalStatus;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The component sheet (/_ui, UI unification phase 2): a developer tool beside
 * hc-hr's own, so it exists only locally and under test.
 */
test('the component sheet shows every section to a signed-in person', function () {
    $this->actingAs(User::factory()->role('Team Member')->create());

    $this->get(route('ui-sheet'))
        ->assertOk()
        ->assertSee('data-testid="ui-sheet"', false)
        ->assertSee(['data-ui-section="status"', 'data-ui-section="buttons"', 'data-ui-section="forms"', 'data-ui-section="table"', 'data-ui-section="dialogs"', 'data-ui-section="empty"'], false)
        ->assertSee(['data-invalid', 'data-panel-head', 'data-panel-title', 'data-ui-empty-icon', 'modal-shell-confirm', 'data-confirm-mark'], false);
});

test('the component sheet asks a guest to sign in', function () {
    $this->get(route('ui-sheet'))->assertRedirect(route('login'));
});

test('the component sheet is a plain 404 outside local and testing', function () {
    app()->detectEnvironment(fn (): string => 'production');

    expect(fn () => app(UiSheetController::class)())->toThrow(NotFoundHttpException::class);
});

test('a refusal is drawn as stopped and anything else critical as late', function () {
    $refused = Blade::render('<x-ui.enum-badge :case="$case" />', ['case' => ProposalStatus::Rejected]);
    $late = Blade::render('<x-status tone="critical">Overdue</x-status>');

    expect($refused)->toContain('data-tone="'.StatusTone::Critical->value.'"')->toContain('data-icon="x-circle"')->toContain('hc-chip--stop')
        ->and($late)->toContain('data-icon="'.StatusTone::Critical->icon().'"')->toContain('hc-chip--late');
});
