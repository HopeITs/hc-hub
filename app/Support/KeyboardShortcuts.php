<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Desk\Destinations;
use Modules\Core\Models\User;

/**
 * hc-hr's go-to keys (UI unification phase 3): "g" then a letter opens a page,
 * and "?" lists the keys (x-ui.keyboard-shortcuts, resources/js/shortcuts.js).
 *
 * A letter is offered only while its page is one the person's sidebar shows
 * (Destinations::allows, the rule the sidebar and the Ask bar read), so a key
 * never leads where the menu would not; the page checks its own permission
 * anyway. Each letter tries its pages in order and takes the first the person
 * may open: "g l" is the team's leave requests for HR and managers, and one's
 * own leaves for everyone else, as in hc-hr.
 */
final class KeyboardShortcuts
{
    /**
     * Letter => destination routes, first allowed wins. The same letters as hc-hr.
     *
     * @var array<string, list<string>>
     */
    public const array GoTo = [
        'd' => ['dashboard'],
        'e' => ['hr.employees.index'],
        'l' => ['hr.leave.team', 'hr.leave.index'],
        'c' => ['hr.contracts.index'],
        'r' => ['hr.recruitment.requests.index', 'hr.recruitment.campaigns.index', 'hr.recruitment.applicants.index', 'hr.recruitment.approvals.pending'],
    ];

    public function __construct(private readonly Destinations $destinations) {}

    /**
     * The go-to keys this person has, with where each leads.
     *
     * @return array<string, array{route: string, label: string, href: string}>
     */
    public function goTo(User $user): array
    {
        $keys = [];

        foreach (self::GoTo as $letter => $routes) {
            foreach ($routes as $route) {
                $page = $this->destinations->find($route);

                if ($page !== null && $this->destinations->allows($user, $route)) {
                    $keys[$letter] = ['route' => $route, 'label' => $page['label'], 'href' => route($route)];

                    break;
                }
            }
        }

        return $keys;
    }
}
