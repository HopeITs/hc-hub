<?php

use App\Livewire\Concerns\Home\HasHomeLayout;
use App\Models\HomeLayout as SavedHomeLayout;
use App\Support\Home\HomeLayout;
use Livewire\Component;
use Livewire\Livewire;
use Modules\Core\Models\User;

/**
 * The home page's $wire methods without the page: the trait on a bare component.
 */
class HomeLayoutPersistenceProbe extends Component
{
    use HasHomeLayout;

    /**
     * @var list<array<string, mixed>>
     */
    public array $layout = [];

    public function render(): string
    {
        $this->layout = $this->dashboardLayout();

        return '<div></div>';
    }
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function savedItem(string $key, array $extra = []): array
{
    return ['key' => $key, 'size' => '6x4', 'pinned' => false, 'hidden' => false, ...$extra];
}

/**
 * @return list<string>
 */
function storedHomeKeys(User $user, string $role): array
{
    return array_column(SavedHomeLayout::query()->where('user_id', $user->getKey())->where('role', $role)->value('layout') ?? [], 'key');
}

test('a saved layout is the caller\'s own, under their role, without what they may not see', function () {
    $user = userWithRole('Team Member');
    $other = userWithRole('Financial');
    SavedHomeLayout::factory()->create(['user_id' => $other->getKey(), 'role' => 'Financial', 'layout' => [savedItem('money')]]);

    $this->actingAs($user);
    Livewire::test(HomeLayoutPersistenceProbe::class)
        ->call('saveLayout', [savedItem('tasks', ['pinned' => true, 'at' => [0, 0]]), savedItem('money'), savedItem('a-transfer')])
        ->assertHasNoErrors();

    $row = SavedHomeLayout::query()->where('user_id', $user->getKey())->sole();

    expect($row->role)->toBe('Team Member')
        ->and($row->layout[0])->toMatchArray(['key' => 'tasks', 'pinned' => true, 'at' => [0, 0]])
        ->and(storedHomeKeys($user, 'Team Member'))->not->toContain('money', 'a-transfer')
        ->and(storedHomeKeys($other, 'Financial'))->toBe(['money']);
});

test('a malformed layout is refused whole and nothing is stored', function (array $item, string $error) {
    $this->actingAs(userWithRole('Team Member'));

    Livewire::test(HomeLayoutPersistenceProbe::class)
        ->call('saveLayout', [$item])
        ->assertHasErrors($error);

    expect(SavedHomeLayout::query()->count())->toBe(0);
})->with([
    'pinned not a boolean' => [savedItem('needs', ['pinned' => 'yes']), 'items.0.pinned'],
    'size not CxR' => [savedItem('needs', ['size' => 'big']), 'items.0.size'],
    'an extra field' => [savedItem('needs', ['html' => '<b>x</b>']), 'items.0'],
    'key not a string' => [savedItem('needs', ['key' => ['needs']]), 'items.0.key'],
    'cell off the grid' => [savedItem('needs', ['at' => [-1, 'x']]), 'items.0.at.0'],
]);

test('each role keeps its own layout', function () {
    $user = userWithRole('Team Member');
    $this->actingAs($user);
    Livewire::test(HomeLayoutPersistenceProbe::class)->call('saveLayout', [savedItem('tasks', ['pinned' => true])]);

    $user->syncRoles(['MEAL']);
    $user = User::query()->findOrFail($user->getKey());
    $this->actingAs($user);
    Livewire::test(HomeLayoutPersistenceProbe::class)->call('saveLayout', [savedItem('coming', ['pinned' => true])]);

    expect(SavedHomeLayout::query()->where('user_id', $user->getKey())->pluck('role')->sort()->values()->all())->toBe(['MEAL', 'Team Member'])
        ->and(storedHomeKeys($user, 'Team Member')[0])->toBe('tasks')
        ->and(storedHomeKeys($user, 'MEAL')[0])->toBe('coming');
});

test('adding a tile saves the layout the same way', function () {
    $user = userWithRole('Team Member');
    $this->actingAs($user);

    Livewire::test(HomeLayoutPersistenceProbe::class)->call('addTile', [savedItem('coming', ['pinned' => true])])->assertHasNoErrors();

    expect(storedHomeKeys($user, 'Team Member')[0])->toBe('coming');
});

test('reset never creates a row, clears a saved one, and the page shows the default again', function () {
    $user = userWithRole('Team Member');
    $this->actingAs($user);

    Livewire::test(HomeLayoutPersistenceProbe::class)->call('resetLayout');
    expect(SavedHomeLayout::query()->count())->toBe(0);

    Livewire::test(HomeLayoutPersistenceProbe::class)->call('saveLayout', [savedItem('coming', ['pinned' => true])]);
    $component = Livewire::test(HomeLayoutPersistenceProbe::class)->call('resetLayout');

    expect(SavedHomeLayout::query()->sole()->layout)->toBeNull()
        ->and($component->get('layout'))->toBe(app(HomeLayout::class)->defaults($user));
});
