<?php

declare(strict_types=1);

namespace App\Livewire\Concerns\Home;

use App\Models\HomeLayout as SavedHomeLayout;
use App\Support\Home\HomeLayout;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Renderless;
use Modules\Core\Models\User;

/**
 * The customisable home screen (App\Support\Home\HomeLayout): the signed-in
 * user's layout for the role they are working under. The browser rearranges
 * the tiles itself and sends the whole layout back; it is validated, cleaned
 * against the catalogue and stored. Self-scoped: only ever the caller's own
 * row, for the caller's role (HomeLayout::roleKey), and a tile the person may
 * not have is dropped. The $wire methods keep hc-hr's names (home-screen.js).
 *
 * The row is created on the first save, never on a read or a reset.
 */
trait HasHomeLayout
{
    /**
     * One catalogue for the whole request. Not a public property: Livewire
     * does not keep it, each request starts fresh.
     */
    protected ?HomeLayout $dashboardTiles = null;

    /**
     * The whole layout as the browser now shows it.
     *
     * @param  array<int, array{key: string, size: string, pinned: bool, hidden: bool, style?: string, fixed?: bool, min?: bool, at?: array{0: int, 1: int}}>  $items
     */
    #[Renderless]
    public function saveLayout(array $items): void
    {
        $user = auth()->user();
        // Only ever the signed-in user's own row (the class docblock): no other permission is needed.
        abort_unless($user instanceof User, 403);

        $valid = Validator::make(['items' => $items], [
            'items' => ['present', 'array', 'list', 'max:'.HomeLayout::MAX_ITEMS],
            'items.*' => ['required', 'array:key,size,pinned,hidden,style,fixed,min,at'],
            'items.*.key' => ['required', 'string', 'max:100'],
            'items.*.size' => ['required', 'string', 'regex:/^\d{1,2}x\d{1,2}$/'],
            'items.*.pinned' => ['required', 'boolean:strict'],
            'items.*.hidden' => ['required', 'boolean:strict'],
            'items.*.style' => ['sometimes', 'string', 'max:20'],
            // Sized by hand: kept at exactly that size (HomeLayout::clean).
            'items.*.fixed' => ['sometimes', 'boolean:strict'],
            // Minimised: hidden, and waiting in the strip under the grid rather than in Add.
            'items.*.min' => ['sometimes', 'boolean:strict'],
            // At a cell: the [column, row] its place is kept at (HomeLayout::clean).
            'items.*.at' => ['sometimes', 'array', 'list', 'size:2'],
            'items.*.at.*' => ['integer', 'min:0', 'max:199'],
        ])->validate();

        SavedHomeLayout::query()->updateOrCreate(
            ['user_id' => $user->getKey(), 'role' => HomeLayout::roleKey($user)],
            ['layout' => $this->dashboardTiles()->clean($user, $valid['items'])],
        );

        $this->dashboardTiles()->forgetStored($user);
    }

    /**
     * Add, for a tile the page never drew: saves exactly as saveLayout does
     * and, unlike it, renders, so the new tile arrives.
     *
     * @param  array<int, array{key: string, size: string, pinned: bool, hidden: bool, style?: string, fixed?: bool, min?: bool}>  $items
     */
    public function addTile(array $items): void
    {
        $this->saveLayout($items);
    }

    /**
     * Back to the role's default layout. Re-renders, so the page shows it.
     */
    public function resetLayout(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        SavedHomeLayout::query()
            ->where('user_id', $user->getKey())
            ->where('role', HomeLayout::roleKey($user))
            ->update(['layout' => null]);

        $this->dashboardTiles()->forgetStored($user);
    }

    /**
     * A ready-made layout (the Desk's ready layouts). Re-renders, so its tiles arrive.
     */
    public function applyPreset(string $id): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $tiles = $this->dashboardTiles();
        $layout = $tiles->presetLayout($user, $id);

        // Client input: a preset this person is not offered changes nothing.
        if ($layout === null) {
            return;
        }

        SavedHomeLayout::query()->updateOrCreate(
            ['user_id' => $user->getKey(), 'role' => HomeLayout::roleKey($user)],
            ['layout' => $tiles->clean($user, $layout)],
        );

        $tiles->forgetStored($user);
    }

    protected function dashboardTiles(): HomeLayout
    {
        return $this->dashboardTiles ??= app(HomeLayout::class);
    }

    /**
     * The caller's cleaned layout for their role: what the page renders.
     *
     * @return list<array{key: string, size: string, pinned: bool, hidden: bool, style?: string, fixed?: bool, min?: bool, at?: array{0: int, 1: int}}>
     */
    protected function dashboardLayout(?HomeLayout $tiles = null): array
    {
        $tiles ??= $this->dashboardTiles();
        $user = $this->homeUser();

        return $tiles->clean($user, $tiles->stored($user));
    }

    private function homeUser(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
