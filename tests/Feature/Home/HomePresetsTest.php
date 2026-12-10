<?php

use App\Livewire\Concerns\Home\HasHomeLayout;
use App\Models\HomeLayout as SavedHomeLayout;
use App\Support\Desk\Panels;
use App\Support\Home\HomeLayout;
use Livewire\Component;
use Livewire\Livewire;

/**
 * The home page's applyPreset without the page: the trait on a bare component.
 */
class HomePresetsProbe extends Component
{
    use HasHomeLayout;

    public function render(): string
    {
        return '<div></div>';
    }
}

test('the presets offered are the Desk\'s ready layouts this role can fill', function (string $role) {
    $user = userWithRole($role);
    $ready = app(Panels::class)->readyLayoutsFor($user);

    expect(app(HomeLayout::class)->presets($user))
        ->toBe(collect($ready)->mapWithKeys(fn (array $layout): array => [$layout['key'] => array_column($layout['entries'], 'panel')])->all());
})->with(['General Manager', 'MEAL', 'Financial', 'Managers', 'Team Member']);

test('applying a preset shows its tiles in order at its sizes and hides the rest', function () {
    $user = userWithRole('Team Member');
    $ready = app(Panels::class)->readyLayoutsFor($user)[0];
    $this->actingAs($user);

    Livewire::test(HomePresetsProbe::class)->call('applyPreset', $ready['key'])->assertHasNoErrors();

    $layout = SavedHomeLayout::query()->where('user_id', $user->getKey())->where('role', 'Team Member')->sole()->layout;
    $shown = array_values(array_filter($layout, fn (array $item): bool => ! $item['hidden']));

    expect(array_column($shown, 'key'))->toBe(array_column($ready['entries'], 'panel'))
        ->and($shown[0]['size'])->toBe($ready['entries'][0]['cols'].'x'.$ready['entries'][0]['rows'])
        ->and(count($layout))->toBe(count(app(Panels::class)->availableTo($user)));
});

test('a preset this role is not offered, or one that does not exist, changes nothing', function () {
    $user = userWithRole('Team Member');
    $unoffered = array_diff(array_keys(app(Panels::class)->readyCatalogue()), array_keys(app(HomeLayout::class)->presets($user)));
    $this->actingAs($user);

    foreach (['nonsense', ...$unoffered] as $id) {
        Livewire::test(HomePresetsProbe::class)->call('applyPreset', $id);
    }

    expect(SavedHomeLayout::query()->count())->toBe(0);
});
