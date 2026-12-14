<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Desk\Destinations;
use App\Support\Desk\Panels;
use App\Support\Home\HomeLayout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\Core\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ToggleDeskItemController extends Controller
{
    /**
     * "Add to desk" from anywhere (a page's header, a Desk tab, the Ask bar,
     * the sidebar's "+"): show an item as a tile on the person's home screen
     * (HomeLayout, their layout for the role they work under), or hide it
     * when it is shown. Never placed twice.
     * The item is named by its id (a panel, page card or button), by a
     * page's route, or by a page's address (a Desk tab's), which resolve to
     * whatever stands for that page (Panels::itemForRoute); a record's page
     * stands in for the page its sidebar link opens, else its register. Only
     * an item the person may see is accepted.
     */
    public function __invoke(Request $request, Panels $panels, HomeLayout $home): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'item' => ['required_without_all:route,url', 'nullable', 'string', 'max:120'],
            'route' => ['required_without_all:item,url', 'nullable', 'string', 'max:120'],
            'url' => ['required_without_all:item,route', 'nullable', 'string', 'max:2000'],
            'placed' => ['sometimes', 'boolean'],
        ]);

        $available = $panels->availableTo($user);
        $route = filled($validated['route'] ?? null) ? (string) $validated['route'] : $this->routeAt((string) ($validated['url'] ?? ''));
        $item = filled($validated['item'] ?? null)
            ? $validated['item']
            : ($route === null ? null : $this->itemForPage($panels, $user, $route));

        abort_unless(is_string($item) && isset($available[$item]), 422);

        $isPlaced = in_array($item, $home->shown($user), true);
        /* "placed" asks for a state rather than a flip, so a double click or a retry cannot undo itself. */
        $wanted = array_key_exists('placed', $validated) ? (bool) $validated['placed'] : ! $isPlaced;

        if ($wanted !== $isPlaced) {
            abort_unless($home->place($user, $item, $wanted), 422);
        }

        return response()->json([
            'item' => $item,
            'title' => $available[$item]['title'],
            'placed' => $wanted,
        ]);
    }

    /**
     * What stands for a page: its own item, else what stands for the page its
     * sidebar link opens (Destinations::currentFor: a monthly report, a donor
     * report or a target report → the Report Tracker), else its register's.
     */
    private function itemForPage(Panels $panels, User $user, string $route): ?string
    {
        return $panels->itemForRoute($user, $route)
            ?? $panels->itemForRoute($user, app(Destinations::class)->currentFor($user, $route)['route'] ?? '')
            ?? $panels->itemForRoute($user, Str::beforeLast($route, '.').'.index');
    }

    /**
     * The route behind a same-site address, or null.
     */
    private function routeAt(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (! is_string($path) || $path === '' || (parse_url($url, PHP_URL_HOST) !== null && parse_url($url, PHP_URL_HOST) !== request()->getHost())) {
            return null;
        }

        try {
            return Route::getRoutes()->match(Request::create($path))->getName();
        } catch (HttpException) {
            return null;
        }
    }
}
