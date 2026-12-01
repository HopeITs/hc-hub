<?php

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;

function renderPager(string $attributes = ''): string
{
    view()->share('errors', new ViewErrorBag);
    $paginator = new LengthAwarePaginator(collect(range(1, 5)), 40, 5, 2, ['path' => '/demo']);

    return Blade::render('<x-ui.pager :paginator="$paginator" '.$attributes.' />', ['paginator' => $paginator]);
}

test('the pager renders the page links and keeps its root hook', function () {
    $html = renderPager();

    expect($html)->toContain('data-finance-pager')
        ->and($html)->toContain('data-flux-pagination')->and($html)->toContain('Showing 6 to 10 of 40');
});

test('the rows-per-page control is off unless asked for', function () {
    expect(renderPager())->not->toContain('per-page-');
});

test('the rows-per-page control binds to the chosen property and marks the active size', function () {
    $html = renderPager('show-sizes :sizes="[\'25\', \'50\']" per-page="50" property="registerRows"');

    expect($html)->toContain('data-test="per-page-25"')
        ->and($html)->toContain('data-test="per-page-50"')
        ->and($html)->toContain('registerRows')
        ->and($html)->toMatch('/aria-pressed="true"[^>]*data-test="per-page-50"|data-test="per-page-50"[^>]*aria-pressed="true"/');
});

test('the default size options match the old funding pager', function () {
    $html = renderPager('show-sizes');

    expect($html)->toContain('per-page-5')->toContain('per-page-10')->toContain('per-page-25');
});
