<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Desk\AskCommands;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Models\User;

/**
 * The Ask bar's instant index for the person asking: only what they may open,
 * take or place (App\Support\Desk\AskCommands). desk-ask.js asks for it when
 * the Ask bar is about to be used, so no page is drawn with it or waits for it.
 */
class AskIndexController extends Controller
{
    public function __invoke(Request $request, AskCommands $commands): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json($commands->payload($user));
    }
}
