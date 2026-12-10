<?php

declare(strict_types=1);

use App\Models\HomeLayout as SavedHomeLayout;
use App\Support\Access\ViewAsRole;
use App\Support\Desk\Panels;
use App\Support\Home\HomeLayout;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;

/*
 * The home screen keeps its tiles in home_layouts (per person and role); the
 * Desk kept them on users.desk_layout as [{panel, size, cols?, rows?}]. Each
 * stored Desk arrangement becomes the home layout of the person's first role
 * (HomeLayout::roleKey without a "viewing as"), in the same order, every tile
 * shown and unpinned (the Desk had neither). A tile the Desk never placed is
 * added hidden when the layout is read (HomeLayout::clean). users.desk_layout
 * is never changed.
 */
return new class extends Migration
{
    /**
     * Copies each Desk layout once: a person who already has a home layout
     * under that role, or who has no role, is skipped, so a second run
     * changes nothing.
     */
    public function up(): void
    {
        $home = app(HomeLayout::class);

        User::query()
            ->whereNotNull('desk_layout')
            ->chunkById(200, function ($users) use ($home): void {
                foreach ($users as $user) {
                    $role = ViewAsRole::realRoles($user)->first()?->name;
                    $items = is_array($user->desk_layout) ? $this->itemsFrom($home, $user->desk_layout) : [];

                    if ($role === null || $items === []) {
                        continue;
                    }

                    $taken = SavedHomeLayout::query()->where('user_id', $user->getKey())->where('role', $role)->exists();

                    if (! $taken) {
                        SavedHomeLayout::query()->create(['user_id' => $user->getKey(), 'role' => $role, 'layout' => $items]);
                    }
                }
            });
    }

    /**
     * Removes the home layouts of people who have a Desk layout (the only
     * rows up() creates; a layout such a person saved since goes too).
     * users.desk_layout stays as it is.
     */
    public function down(): void
    {
        DB::table('home_layouts')
            ->whereIn('user_id', DB::table('users')->whereNotNull('desk_layout')->select('id'))
            ->delete();
    }

    /**
     * The Desk's entries as home items: unknown or repeated ids dropped, a
     * card at its Desk columns and rows kept inside the card's bounds, a
     * button at its default one cell (the Desk drew every button three
     * columns wide only because it had no smaller step).
     *
     * @param  array<mixed>  $entries
     * @return list<array{key: string, size: string, pinned: bool, hidden: bool}>
     */
    private function itemsFrom(HomeLayout $home, array $entries): array
    {
        $items = [];

        foreach ($entries as $entry) {
            $key = is_array($entry) ? ($entry['panel'] ?? null) : null;

            if (! is_string($key) || isset($items[$key])) {
                continue;
            }

            if ($home->isApp($key)) {
                $size = $home->defaultSize($key);
            } elseif ($home->isWidget($key)) {
                $size = $this->cardSize($home, $key, $entry);
            } else {
                continue;
            }

            $items[$key] = ['key' => $key, 'size' => $size, 'pinned' => false, 'hidden' => false];
        }

        return array_slice(array_values($items), 0, HomeLayout::MAX_ITEMS);
    }

    /**
     * The Desk's columns and rows (or its size's columns and the card's own
     * height), kept inside the card's bounds by the engine.
     *
     * @param  array<string, mixed>  $entry
     */
    private function cardSize(HomeLayout $home, string $key, array $entry): string
    {
        [$defaultCols, $defaultRows] = explode('x', $home->defaultSize($key));
        $named = is_string($entry['size'] ?? null) ? (Panels::Sizes[$entry['size']] ?? null) : null;
        $cols = is_numeric($entry['cols'] ?? null) ? (int) $entry['cols'] : ($named ?? (int) $defaultCols);
        $rows = is_numeric($entry['rows'] ?? null) ? (int) $entry['rows'] : (int) $defaultRows;

        return $home->size($key, $cols.'x'.$rows);
    }
};
