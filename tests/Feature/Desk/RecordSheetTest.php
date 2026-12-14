<?php

use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Tracking\Models\AnnualPlan;
use Modules\Tracking\Models\Donor;
use Modules\Tracking\Models\DonorProposal;
use Modules\Tracking\Models\DonorReport;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\Report;
use Modules\Tracking\Models\Task;

test('every record opens as its own full page, not a sheet over its register', function (string $url) {
    $response = $this->actingAs(User::factory()->role('Super Admin')->create())->get($url);

    // One way back and a breadcrumb: a Back link above a dk-crumb trail, or the
    // trail that starts with its own back pill (back-in-crumbs, e.g. funding agreements).
    expect($response->getContent())
        ->toMatch('/class="dk-back"|data-detail-crumb-back/')
        ->toMatch('/dk-crumb|data-detail-crumb-back/');

    $response
        ->assertOk()
        ->assertSee('class="dk-scope"', false)
        ->assertSee('aria-label="'.__('ui.breadcrumb').'"', false)
        ->assertDontSee('data-desk-record-host', false)
        ->assertDontSee('data-desk-record', false)
        ->assertDontSee('dk-record-sheet', false);
})->with([
    'annual plan' => fn () => route('annual-plans.show', AnnualPlan::factory()->create()),
    'donor report' => fn () => route('donor-reports.show', DonorReport::factory()->create()),
    'donor report compose' => fn () => route('donor-reports.compose'),
    'donor' => fn () => route('donors.show', Donor::factory()->create()),
    'funding agreement' => fn () => route('funding-agreements.show', DonorProposal::factory()->create()),
    'monthly report' => fn () => route('monthly-reports.show', MonthlyReport::factory()->create()),
    'report' => fn () => route('reports.show', Report::factory()->create()),
    'task' => fn () => route('tasks.show', Task::factory()->create()),
    'program' => fn () => route('programs.show', Program::factory()->create()),
]);

test('a program opens as its own page, not a sheet over the projects register', function () {
    $program = Program::factory()->create(['name_en' => 'Children University']);

    $this->actingAs(User::factory()->role('Super Admin')->create())
        ->get(route('programs.show', $program))
        ->assertOk()
        ->assertSee('class="dk-scope"', false)
        ->assertSee('href="'.route('programs.index').'" wire:navigate', false)
        ->assertSee('Children University')
        ->assertSee('class="dk-story', false)
        ->assertDontSee('data-desk-record-host', false);
});

test('a record the viewer may not open is still refused', function () {
    $task = Task::factory()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('tasks.show', $task))
        ->assertForbidden();
});
