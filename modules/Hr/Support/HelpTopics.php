<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

use Illuminate\Http\Request;
use Modules\Core\Models\User;

/**
 * Page-context help (hc-hr D3, ported 2026-12-12): which help topics exist,
 * and which of them belong to the page being rendered.
 *
 * The copy lives in lang/{en,ar}/help.php under help.topics.<key>.
 * Everything the panel can show is resolved here, during the full page render,
 * and handed to <x-hr::help.panel> as plain data, so opening help, searching and
 * moving between topics never asks the server anything: an open form keeps
 * its state because nothing reaches its Livewire component.
 *
 * Like ProductTour, the page is read while the full page renders, never inside
 * a Livewire update (whose route is `livewire.update`).
 *
 * `permission` only decides whether a topic is relevant to the active role
 * (an employee has no use for contract help). It grants nothing and hides
 * nothing sensitive: help text holds no figures and no personal data.
 */
class HelpTopics
{
    /**
     * Topic key => options. `points` is the number of bullet lines in its copy.
     *
     * @var array<string, array{points: int, permission?: string}>
     */
    public const TOPICS = [
        'leave-units' => ['points' => 6],
        'leave-balance' => ['points' => 5],
        'contract-types' => ['points' => 5, 'permission' => 'contracts.view'],
        'auto-renew' => ['points' => 5, 'permission' => 'contracts.view'],
        'position-dependencies' => ['points' => 5, 'permission' => 'contracts.view'],
        // Item 19 (UX review): the flows a new HR officer meets with no guide.
        'hiring-flow' => ['points' => 5, 'permission' => 'recruitment-requests.view'],
        'hiring-convert' => ['points' => 4, 'permission' => 'recruitment-applicants.convert-hires'],
        'attendance-month' => ['points' => 5],
        'first-days' => ['points' => 4],
        'probation-review' => ['points' => 3],
    ];

    /**
     * Route name (request()->routeIs() patterns allowed) => topics of that page,
     * in the order the panel lists them under "On this page".
     *
     * @var array<string, list<string>>
     */
    public const ROUTES = [
        'dashboard' => ['leave-balance', 'leave-units'],
        'hr.leave.index' => ['leave-units', 'leave-balance'],
        'hr.leave.team' => ['leave-units', 'leave-balance'],
        'hr.leave.balances' => ['leave-balance', 'leave-units'],
        'hr.contracts.create' => ['contract-types', 'position-dependencies', 'auto-renew'],
        'hr.contracts.renew' => ['contract-types', 'position-dependencies', 'auto-renew'],
        'hr.contracts.edit' => ['contract-types', 'auto-renew', 'position-dependencies'],
        'hr.contracts.show' => ['contract-types', 'auto-renew'],
        'hr.contracts.index' => ['contract-types', 'auto-renew', 'position-dependencies'],
        'hr.recruitment.requests.index' => ['hiring-flow'],
        'hr.recruitment.requests.create' => ['hiring-flow'],
        'hr.recruitment.requests.direct-open' => ['hiring-flow'],
        'hr.recruitment.campaigns.index' => ['hiring-flow'],
        'hr.recruitment.applicants.index' => ['hiring-flow'],
        'hr.recruitment.applicants.show' => ['hiring-flow', 'hiring-convert'],
        'hr.recruitment.interviews.index' => ['hiring-flow'],
        'hr.recruitment.offers.index' => ['hiring-convert', 'hiring-flow'],
        'hr.recruitment.offers.show' => ['hiring-convert', 'hiring-flow'],
        'hr.recruitment.offers.convert' => ['hiring-convert', 'first-days'],
        'hr.employees.create' => ['hiring-convert', 'first-days'],
        'hr.employees.edit' => ['first-days'],
        'hr.attendance.timesheets' => ['attendance-month'],
        'hr.attendance.upload' => ['attendance-month'],
        'hr.onboarding.my-first-days' => ['first-days'],
        'hr.onboarding.policies' => ['first-days'],
        'hr.probation.show' => ['probation-review'],
    ];

    /**
     * Topic keys of the page $routeName, filtered to the ones $user may use.
     *
     * @return list<string>
     */
    public static function keysForRoute(?string $routeName, ?User $user = null): array
    {
        $keys = $routeName !== null ? (self::ROUTES[$routeName] ?? []) : [];

        return array_values(array_filter($keys, fn (string $key) => self::relevantTo($key, $user)));
    }

    /**
     * Everything the panel needs, in the current locale.
     *
     * @return array{current: list<string>, topics: list<array{key: string, title: string, summary: string, points: list<string>, keywords: string}>}
     */
    public static function forRequest(Request $request, ?User $user = null): array
    {
        $topics = [];

        foreach (array_keys(self::TOPICS) as $key) {
            if (self::relevantTo($key, $user)) {
                $topics[] = self::topic($key);
            }
        }

        return [
            'current' => self::keysForRoute($request->route()?->getName(), $user),
            'topics' => $topics,
        ];
    }

    /**
     * One topic's copy in the current locale.
     *
     * @return array{key: string, title: string, summary: string, points: list<string>, keywords: string}
     */
    public static function topic(string $key): array
    {
        $points = [];

        for ($i = 1; $i <= self::TOPICS[$key]['points']; $i++) {
            $points[] = __("help.topics.{$key}.points.{$i}");
        }

        return [
            'key' => $key,
            'title' => __("help.topics.{$key}.title"),
            'summary' => __("help.topics.{$key}.summary"),
            'points' => $points,
            'keywords' => __("help.topics.{$key}.keywords"),
        ];
    }

    /**
     * Every translation key a topic's copy uses, for the EN/AR parity test.
     *
     * @return list<string>
     */
    public static function translationKeys(string $key): array
    {
        $keys = ["help.topics.{$key}.title", "help.topics.{$key}.summary", "help.topics.{$key}.keywords"];

        for ($i = 1; $i <= self::TOPICS[$key]['points']; $i++) {
            $keys[] = "help.topics.{$key}.points.{$i}";
        }

        return $keys;
    }

    private static function relevantTo(string $key, ?User $user): bool
    {
        $permission = self::TOPICS[$key]['permission'] ?? null;

        return $permission === null || ($user?->can($permission) ?? false);
    }
}
