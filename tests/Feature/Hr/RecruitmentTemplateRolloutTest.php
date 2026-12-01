<?php

use App\Models\Role;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Support\Recruitment\Access;

/*
| UI 4.2: the recruitment pages follow the Phase 3 templates. The registers
| still render with the shared controls, and the folder keeps no page-local
| pager, raw Flux button or `!` width override.
*/

function recruitmentSuperAdmin(): User
{
    Role::findOrCreate('super-admin', 'web');
    $user = User::factory()->create();
    $user->syncRoles(['super-admin']);
    $user->forceFill(['active_role_id' => Role::findByName('super-admin', 'web')->id])->save();
    Access::flush();

    return $user;
}

test('recruitment registers render with the shared controls', function (string $component) {
    Livewire::actingAs(recruitmentSuperAdmin())->test($component)->assertOk();
})->with([
    'hr::recruitment.applicants.index',
    'hr::recruitment.campaigns.index',
    'hr::recruitment.interviews.index',
    'hr::recruitment.offers.index',
    'hr::recruitment.requests.index',
    'hr::recruitment.indicators.rules',
]);

test('the applicants register offers its stage filter as pressed toggle buttons', function () {
    Livewire::actingAs(recruitmentSuperAdmin())->test('hr::recruitment.applicants.index')
        ->assertSeeHtml('data-test="stage-all"')
        ->assertSeeHtml('aria-pressed="true"');
});

test('recruitment pages keep to the shared pager, button and width rules', function () {
    $files = collect(File::allFiles(base_path('modules/Hr/resources/views/pages/recruitment')))
        ->reject(fn ($file) => str_contains($file->getRelativePath(), 'careers'));

    foreach ($files as $file) {
        $source = $file->getContents();

        expect($source)->not->toContain('<flux:pagination')
            ->and($source)->not->toContain('<flux:button')
            ->and(preg_match('/\bw-\d+!/', $source))->toBe(0, $file->getRelativePathname());
    }

    $rules = collect($files)->first(fn ($file) => str_ends_with($file->getFilename(), 'rules.blade.php') && ! str_starts_with($file->getFilename(), '_'));

    expect(substr_count($rules->getContents(), "\n"))->toBeLessThan(750);
});

test('the indicator rules page uses the shared fields for its two defaults', function () {
    Livewire::actingAs(recruitmentSuperAdmin())->test('hr::recruitment.indicators.rules')
        ->assertSeeHtml('id="defaultYears"')
        ->assertSeeHtml('id="defaultLevel"')
        ->assertDontSeeHtml('<select id="defaultLevel"')
        ->set('defaultYears', '99')
        ->call('save')
        ->assertHasErrors('defaultYears');
});
