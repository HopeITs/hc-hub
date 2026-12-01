<?php

use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Spatie\Permission\Models\Permission;

/*
| The employee directory is the reference List page (UI plan task 3.1):
| register → filter bar → data-table with a loading skeleton → empty state →
| the shared pager, built from the shared components only.
*/

test('the employee list renders the shared pager and the table skeleton', function () {
    $viewer = User::factory()->create()->givePermissionTo(Permission::findOrCreate('employees.view'))->refresh();
    Contract::factory()->for(Employee::factory())->create();

    Livewire::actingAs($viewer)->test('hr::employees.index')
        ->assertSeeHtml('data-finance-pager')
        ->assertSeeHtml('data-data-table-loading');
});

test('the employee list source has no raw controls, arbitrary text sizes or important overrides', function (string $file) {
    $source = file_get_contents(base_path('modules/Hr/resources/views/pages/employees/'.$file));

    expect($source)->not->toMatch('/<(button|input)\b/i')
        ->and($source)->not->toMatch('/text-\[[^\]]+\]/')
        ->and($source)->not->toMatch('/(?<=[\s"\'`])[a-z][\w:\[\]\.\/%#-]*-[\w:\[\]\.\/%#-]*!(?=[\s"\'`>])/');
})->with(['⚡index.blade.php', '_index-table.blade.php']);

test('the needs-review mark is the shared status chip', function () {
    $source = file_get_contents(base_path('modules/Hr/resources/views/pages/employees/_index-table.blade.php'));

    expect($source)->toMatch('/<x-ui\.chip\b[^>]*data-test="needs-review"/');
});
