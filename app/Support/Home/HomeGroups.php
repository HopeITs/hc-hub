<?php

declare(strict_types=1);

namespace App\Support\Home;

use App\Support\Desk\Destinations;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;

/**
 * The hub's page groups as the home screen filters by them (home-screen.js
 * `group`): the sidebar's groups (Destinations::sidebarFor), each with the
 * pages this person may open. A group with no page is left out.
 */
final class HomeGroups
{
    /**
     * @return list<array{id: string, label: string, icon: string, href: string, page: string, pages: list<array{id: string, label: string, href: string}>}>
     */
    public static function for(User $user): array
    {
        $groups = [];

        foreach (app(Destinations::class)->sidebarFor($user) as $group) {
            $pages = [];

            foreach ($group['items'] as $item) {
                if (Route::has($item['route'])) {
                    $pages[] = ['id' => $item['route'], 'label' => $item['label'], 'href' => route($item['route'])];
                }
            }

            if ($pages === []) {
                continue;
            }

            $groups[] = [
                'id' => $group['group'],
                'label' => $group['label'],
                'icon' => $group['icon'],
                'href' => $pages[0]['href'],
                'page' => $pages[0]['label'],
                'pages' => $pages,
            ];
        }

        return $groups;
    }
}
