<?php

declare(strict_types=1);

use App\Support\Desk\Destinations;
use App\Support\Desk\Panels;
use App\Support\Desk\Shortcuts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;
use stdClass;

return new class extends Migration
{
    /**
     * Quick access is gone (UI 5.3): what each person kept there becomes a
     * button card at the end of their Desk.
     *
     * users.desk_quick_access holds the Ask bar's row keys: `go:<route>` for a
     * page becomes its page button `g-<slug>`, `new:<key>` for an action its
     * "New …" button `a-<key>`. Each is appended to users.desk_layout as
     * {panel, size: 'S'}; Panels::layoutFor() sizes it and drops whatever the
     * person may no longer open, so nothing here needs to know permissions.
     * Someone still on their role's starting Desk gets that layout written out
     * first, so their Desk only gains the buttons. The old key is then cleared,
     * which makes a second run change nothing.
     */
    public function up(): void
    {
        DB::table('users')
            ->whereNotNull('desk_quick_access')
            ->select(['id', 'desk_layout', 'desk_quick_access'])
            ->chunkById(200, function ($users): void {
                foreach ($users as $user) {
                    $this->moveOnto($user);
                }
            });
    }

    /**
     * The buttons are ordinary Desk cards now and stay where they landed.
     */
    public function down(): void {}

    private function moveOnto(stdClass $user): void
    {
        $buttons = $this->buttonsFrom(json_decode((string) $user->desk_quick_access, true));
        $stored = json_decode((string) $user->desk_layout, true);
        $changes = ['desk_quick_access' => null];

        if ($buttons !== []) {
            $layout = is_array($stored) ? array_values($stored) : $this->startingLayout((int) $user->id);
            $placed = array_column(array_filter($layout, is_array(...)), 'panel');

            foreach ($buttons as $button) {
                if (! in_array($button, $placed, true)) {
                    $layout[] = ['panel' => $button, 'size' => 'S'];
                    $placed[] = $button;
                }
            }

            $changes['desk_layout'] = json_encode($layout);
        }

        DB::table('users')->where('id', $user->id)->update($changes);
    }

    /**
     * @return list<string>
     */
    private function buttonsFrom(mixed $keys): array
    {
        $buttons = [];

        foreach (is_array($keys) ? $keys : [] as $key) {
            $button = match (true) {
                ! is_string($key) => null,
                str_starts_with($key, 'new:') => Shortcuts::ActionPrefix.substr($key, 4),
                str_starts_with($key, 'go:') => Shortcuts::PagePrefix.Destinations::slugOf($this->currentRoute(substr($key, 3))),
                default => null,
            };

            if ($button !== null && ! in_array($button, $buttons, true)) {
                $buttons[] = $button;
            }
        }

        return $buttons;
    }

    /**
     * The HR inbox page is gone (UI 5.4): its button is the Waiting on me card.
     */
    private function currentRoute(string $route): string
    {
        return $route === 'hr.inbox' ? 'waiting.index' : $route;
    }

    /**
     * @return list<array{panel: string, size: string}>
     */
    private function startingLayout(int $userId): array
    {
        $user = User::query()->find($userId);

        return $user === null ? [] : app(Panels::class)->defaultLayoutFor($user);
    }
};
