<?php

declare(strict_types=1);

namespace App\Support\WorkItems;

use App\Support\Desk\AccessFingerprint;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Models\User;

/**
 * How many things wait on the signed-in person: the rows "Waiting on me"
 * lists under Everything, each once. It is the number on the sidebar's
 * Dashboard link (as hc-hr's). Counting reads every source, about thirty
 * queries, so no page does it: a page shows the last number known, and once
 * that is a minute old the sidebar asks for a new one (WaitingCountController).
 */
final class WaitingCount
{
    private const int FRESH_SECONDS = 60;

    private const int KEEP_SECONDS = 86400;

    public function __construct(private ModuleRegistry $modules) {}

    /**
     * The last number known, and whether it is time to count again.
     *
     * @return array{count: int, due: bool}
     */
    public function known(User $user): array
    {
        $known = Cache::get($this->key($user));

        if (! is_array($known)) {
            return ['count' => 0, 'due' => true];
        }

        return ['count' => (int) $known['count'], 'due' => now()->getTimestamp() - (int) $known['at'] >= self::FRESH_SECONDS];
    }

    public function refresh(User $user): int
    {
        $count = $this->read($user);
        Cache::put($this->key($user), ['count' => $count, 'at' => now()->getTimestamp()], self::KEEP_SECONDS);

        return $count;
    }

    private function key(User $user): string
    {
        return 'waiting.known.'.AccessFingerprint::of($user);
    }

    private function read(User $user): int
    {
        $refs = [];

        foreach ($this->modules->workItemSources() as $source) {
            if ($source->allows($user)) {
                array_push($refs, ...array_column($source->items($user), 'ref'));
            }
        }

        return count(array_unique($refs));
    }
}
