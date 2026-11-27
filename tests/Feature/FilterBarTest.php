<?php

use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Tracking\Models\Indicator;
use Modules\Tracking\Models\Result;
use Spatie\Permission\Models\Permission;

test('the filter bar draws a chip for each active filter and a clear-all button', function () {
    $html = Blade::render(<<<'BLADE'
        <x-ui.filter-bar :chips="[
            ['label' => 'Program', 'value' => 'Education', 'clear' => 'program'],
            ['label' => 'City', 'value' => '', 'clear' => 'city'],
        ]">
            <span>inline</span>
        </x-ui.filter-bar>
    BLADE);

    expect($html)
        ->toContain('data-filter-chips')
        ->toContain('Education')
        ->toContain('data-filter-clear-all')
        ->toContain('wire:click="clearFilters"')
        ->toContain('wire:click="$set(\'program\', \'\')"')
        ->not->toContain('City:');
});

test('the filter bar draws no chip row when nothing is filtered and no more-filters toggle without a more slot', function () {
    $html = Blade::render('<x-ui.filter-bar :chips="[[\'label\' => \'City\', \'value\' => \'\', \'clear\' => \'x\']]"><span>inline</span></x-ui.filter-bar>');

    expect($html)
        ->not->toContain('data-filter-chips')
        ->not->toContain('more-filters-button');
});

test('the filter bar opens More filters by itself when a filter inside it is active', function () {
    $closed = Blade::render('<x-ui.filter-bar><x-slot:more><span>extra</span></x-slot:more></x-ui.filter-bar>');
    $open = Blade::render('<x-ui.filter-bar :more-active="2"><x-slot:more><span>extra</span></x-slot:more></x-ui.filter-bar>');

    expect($closed)->toContain('more-filters-button')->toContain('open: false')->not->toContain('data-more-count')
        ->and($open)->toContain('open: true')->toContain('data-more-count');
});

test('the employee list shows a chip for the chosen program and clears it', function () {
    $user = User::factory()->create()->givePermissionTo(Permission::findOrCreate('employees.view'))->refresh();
    $program = Program::factory()->create(['name' => 'Chipped Program']);
    Employee::factory()->create();

    Livewire::actingAs($user)->test('hr::employees.index')
        ->assertDontSeeHtml('data-filter-chips')
        ->set('program', (string) $program->id)
        ->assertSeeHtml('data-filter-chips')
        ->assertSeeHtml('data-filter-clear-all')
        ->set('program', '')
        ->assertDontSeeHtml('data-filter-chips');
});

test('the indicator list shows chips for its filters, including the ones behind More filters', function () {
    $user = User::factory()->role('General Manager')->create();
    Indicator::factory()->create(['result_id' => Result::factory()->create()->id, 'name' => 'People reached']);

    Livewire::actingAs($user)->test('tracking::indicators.index')
        ->assertDontSeeHtml('data-filter-chips')
        ->set('search', 'reached')
        ->set('level', 'impact')
        ->assertSeeHtml('data-filter-chips')
        ->assertSeeHtml('data-more-count')
        ->call('clearFilters')
        ->assertDontSeeHtml('data-filter-chips');
});
