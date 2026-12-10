<?php

use App\Support\Home\HomeGroups;
use App\Support\Home\HomeLayout;

/**
 * The hub row above the home grid: My layout, the categories menu that
 * filters the grid by page group, and a card per group linking its pages.
 * It replaces the Desk's quick-group dropdowns.
 */
test('the hub offers My layout, a category per page group and each group\'s pages', function () {
    $user = userWithRole('Financial');
    $groups = HomeGroups::for($user);

    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

    expect($groups)->not->toBeEmpty()
        ->and($html)->toContain('data-testid="dashboard-hub"')
        ->and($html)->toContain('data-hub="my-layout"')
        ->and($html)->toContain('data-testid="dashboard-categories"')
        ->and($html)->toContain('data-hub-clear')
        ->and($html)->toContain('data-testid="dashboard-filter-empty"')
        ->and($html)->not->toContain('data-desk-groups');

    foreach ($groups as $group) {
        expect($html)->toContain('role="menuitemcheckbox" data-hub="'.$group['id'].'"')
            ->and($html)->toContain('data-hub-card="'.$group['id'].'"');

        foreach ($group['pages'] as $page) {
            expect($html)->toContain('data-hub-page="'.$page['id'].'"');
        }
    }
});

test('the grid filters by the same groups the hub offers', function () {
    $user = userWithRole('Financial');
    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
    preg_match('/data-home="([^"]*)"/', $html, $match);
    $config = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);

    expect(array_keys($config['groups']))->toEqualCanonicalizing(array_column(HomeGroups::for($user), 'id'))
        ->and($config['groups'])->toEqual(app(HomeLayout::class)->groupTiles($user, array_column($config['layout'], 'key')));
});
