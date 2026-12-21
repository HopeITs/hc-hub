<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\WorkItems\WaitingCount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Models\User;

/**
 * The number on the sidebar's Dashboard link, counted afresh. side-nav.js asks
 * for it after the page has opened, so no page waits for the count.
 */
class WaitingCountController extends Controller
{
    public function __invoke(Request $request, WaitingCount $waiting): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $count = $waiting->refresh($user);

        return response()->json([
            'count' => $count,
            'label' => trans_choice('navigation.waiting_count', $count, ['count' => $count]),
        ]);
    }
}
