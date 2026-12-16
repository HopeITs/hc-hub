<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Route;
use LogicException;
use Modules\Core\Models\User;

/**
 * The Settings place's one reader (hub navigation D21): every card the
 * modules registered (ModuleRegistry::addSettingCards), cut down to the ones
 * the viewer's own rules show. The page and its sidebar item both ask here;
 * nothing else filters cards.
 *
 * A card's rule is the whole answer: an administrator gets no card the rule
 * does not give, because a card must never lead to a page that refuses them.
 */
final class SettingCatalog
{
    public function __construct(private readonly ModuleRegistry $modules) {}

    /**
     * The cards the user may see, in registration order: the modules in the
     * order they registered, each module's cards in its own order. `title`,
     * `lead` and `heading` (the module's name) are translation keys.
     *
     * @return list<array{key: string, route: string, parameters: array<string, string|int>, title: string, lead: string, icon: string, heading: string}>
     */
    public function for(User $user): array
    {
        $cards = [];

        foreach ($this->modules->settingCardSources() as $source) {
            $heading = $source->heading();

            foreach ($source->cards() as $card) {
                if (! $this->routeExists($card['key'], $card['route']) || ! ($card['allows'])($user)) {
                    continue;
                }

                $cards[] = [
                    'key' => $card['key'],
                    'route' => $card['route'],
                    'parameters' => $card['parameters'],
                    'title' => $card['title'],
                    'lead' => $card['lead'],
                    'icon' => $card['icon'],
                    'heading' => $heading,
                ];
            }
        }

        return $cards;
    }

    /**
     * Whether the user has at least one card: the sidebar item's rule.
     */
    public function hasAny(User $user): bool
    {
        return $this->for($user) !== [];
    }

    /**
     * A card that names a route which does not exist is a programming error:
     * it throws wherever a developer or a test will see it. Production
     * reports it and leaves the card out, so one module's mistake cannot take
     * the sidebar (which asks this catalog on every page) down for everyone.
     */
    private function routeExists(string $key, string $route): bool
    {
        if (Route::has($route)) {
            return true;
        }

        $error = new LogicException("Setting card [{$key}] opens the route [{$route}], which does not exist.");

        if (! app()->isProduction()) {
            throw $error;
        }

        report($error);

        return false;
    }
}
