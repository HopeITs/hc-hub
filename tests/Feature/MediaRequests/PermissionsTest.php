<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\Artisan;

/*
| The media-requests permission group and what each built-in role holds (M02).
*/

const MEDIA_ACTIONS = ['view-own', 'create', 'approve', 'work', 'manage', 'view-log', 'export'];

/**
 * @return list<string>
 */
function mediaPermissionsOf(string $role): array
{
    return Role::findByName($role, 'web')->permissions
        ->pluck('name')
        ->filter(fn (string $name): bool => str_starts_with($name, 'media-requests.'))
        ->map(fn (string $name): string => substr($name, strlen('media-requests.')))
        ->values()
        ->all();
}

test('the catalog lists every media-requests action and sync creates them', function () {
    expect(config('access-control.groups.media-requests'))->toBe(MEDIA_ACTIONS);

    Artisan::call('permissions:sync');

    foreach (MEDIA_ACTIONS as $action) {
        expect(Permission::query()->where('name', "media-requests.{$action}")->exists())->toBeTrue();
    }
});

test('each role holds exactly its media-requests baseline', function (string $role, array $actions) {
    Artisan::call('permissions:sync');

    expect(mediaPermissionsOf($role))->toEqualCanonicalizing($actions);
})->with([
    'Team Member' => ['Team Member', ['view-own', 'create']],
    'Public Relations' => ['Public Relations', ['view-own', 'create']],
    'Public Relations Manager' => ['Public Relations Manager', ['view-own', 'create']],
    'MEAL' => ['MEAL', ['view-own', 'create']],
    'Financial' => ['Financial', ['view-own', 'create']],
    'Managers' => ['Managers', ['view-own', 'create', 'approve']],
    'Media Team' => ['Media Team', ['view-own', 'create', 'work']],
    'Media Manager' => ['Media Manager', ['view-own', 'create', 'work', 'manage', 'view-log', 'export']],
    'General Manager' => ['General Manager', ['view-own', 'create', 'approve', 'manage', 'view-log', 'export']],
    'Super Admin' => ['Super Admin', MEDIA_ACTIONS],
]);

test('only Managers, the General Manager and Super Admin approve; only the media roles and Super Admin work', function () {
    Artisan::call('permissions:sync');

    $holders = fn (string $action): array => Role::query()
        ->whereHas('permissions', fn ($query) => $query->where('name', "media-requests.{$action}"))
        ->pluck('name')
        ->all();

    expect($holders('approve'))->toEqualCanonicalizing(['Managers', 'General Manager', 'Super Admin'])
        ->and($holders('work'))->toEqualCanonicalizing(['Media Team', 'Media Manager', 'Super Admin'])
        ->and($holders('manage'))->toEqualCanonicalizing(['Media Manager', 'General Manager', 'Super Admin']);
});
