<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use stdClass;

return new class extends Migration
{
    private const string HrInbox = 'g-hr-inbox';

    private const string WaitingOnMe = 'g-waiting';

    /**
     * The HR inbox page card is gone (UI 5.4), but the quick-access move
     * (2026_12_02_143815) placed it on some Desks. Each such card becomes the
     * Waiting on me card where it stood, or is dropped when that card is
     * already on the Desk. Desks without it are left alone, so a second run
     * changes nothing.
     */
    public function up(): void
    {
        DB::table('users')
            ->where('desk_layout', 'like', '%'.self::HrInbox.'%')
            ->select(['id', 'desk_layout'])
            ->chunkById(200, function ($users): void {
                foreach ($users as $user) {
                    $this->replaceOn($user);
                }
            });
    }

    /**
     * The HR inbox card cannot come back: its page no longer exists.
     */
    public function down(): void {}

    private function replaceOn(stdClass $user): void
    {
        $layout = json_decode((string) $user->desk_layout, true);

        if (! is_array($layout)) {
            return;
        }

        $placed = array_column(array_filter($layout, is_array(...)), 'panel');
        $hasWaiting = in_array(self::WaitingOnMe, $placed, true);
        $rewritten = [];

        foreach ($layout as $entry) {
            if (is_array($entry) && ($entry['panel'] ?? null) === self::HrInbox) {
                if ($hasWaiting) {
                    continue;
                }

                $entry['panel'] = self::WaitingOnMe;
                $hasWaiting = true;
            }

            $rewritten[] = $entry;
        }

        if ($rewritten !== array_values($layout)) {
            DB::table('users')->where('id', $user->id)->update(['desk_layout' => json_encode($rewritten)]);
        }
    }
};
