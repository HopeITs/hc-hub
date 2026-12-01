<?php

use Livewire\Livewire;
use Modules\Core\Models\User;
use Spatie\Permission\Models\Permission;

/*
| The contract form is the reference Form page (UI plan task 3.3):
| detail-header → form-section groups → sticky save bar with the unsaved
| guard, each error under its field, built from the shared components only.
*/

beforeEach(function () {
    $this->hr = User::factory()->role('HR-SYR')->create();
    $this->hr->givePermissionTo(...array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), ['contracts.view', 'contracts.create']));
    $this->hr = $this->hr->fresh();
});

test('the contract form groups its fields in form sections above the guarded save bar', function () {
    $html = Livewire::actingAs($this->hr)->test('hr::contracts.form')->html();

    expect(substr_count($html, 'class="form-section"'))->toBe(3)
        ->and($html)->toContain('data-test="save-contract"')
        ->and($html)->toContain('x-data="unsavedGuard');
});

test('a refused save marks the section holding the field and shows the error under it', function () {
    Livewire::actingAs($this->hr)->test('hr::contracts.form')
        ->set('form.employee_id', null)
        ->call('save')
        ->assertHasErrors('form.employee_id')
        ->assertSeeHtml('data-invalid-count="1"')
        ->assertSeeHtml('aria-invalid="true"');
});

test('the contract form source has no raw controls, arbitrary text sizes or important overrides', function (string $file) {
    $source = file_get_contents(base_path('modules/Hr/resources/views/pages/contracts/'.$file));

    expect($source)->not->toMatch('/<(button|input)\b/i')
        ->and($source)->not->toMatch('/text-\[[^\]]+\]/')
        ->and($source)->not->toMatch('/(?<=[\s"\'`])[a-z][\w:\[\]\.\/%#-]*-[\w:\[\]\.\/%#-]*!(?=[\s"\'`>])/')
        ->and($source)->not->toContain('<x-ui.panel');
})->with(['⚡form.blade.php', '_form-schedule.blade.php', '_form-pay.blade.php']);
