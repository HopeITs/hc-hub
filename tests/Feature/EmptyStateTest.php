<?php

use Illuminate\Support\Facades\Blade;

function emptyStateXPath(string $html): DOMXPath
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);

    return new DOMXPath($document);
}

test('the empty state is hc-hr\'s dashed box with an ink-3 icon, a bold line, a help line and an action', function () {
    $xpath = emptyStateXPath(Blade::render(<<<'BLADE'
        <x-center-empty-state icon="inbox" title="No tasks yet" description="Add the first task to start.">
            <x-slot:action><button type="button">Add task</button></x-slot:action>
        </x-center-empty-state>
        BLADE));
    $root = $xpath->query('//*[@data-ui-empty]')->item(0);

    expect(explode(' ', $root->getAttribute('class')))->toContain('border-dashed', 'rounded-surface', 'bg-card')
        ->and($root->getAttribute('role'))->toBe('status')
        ->and($root->getAttribute('data-state'))->toBe('empty')
        ->and(explode(' ', $xpath->query('//*[@data-ui-empty-icon]')->item(0)->getAttribute('class')))->toContain('text-ink-3')
        ->and(trim($xpath->query('//h2[@data-ui-empty-heading]')->item(0)->textContent))->toBe('No tasks yet')
        ->and(trim($xpath->query('//*[@data-ui-empty-body]')->item(0)->textContent))->toBe('Add the first task to start.')
        ->and(trim($xpath->query('//button')->item(0)->textContent))->toBe('Add task');
});

test('the empty state omits the help line when no description is given', function () {
    $html = Blade::render('<x-center-empty-state icon="check" title="All done" />');

    expect($html)->toContain('All done')
        ->and($html)->not->toContain('data-ui-empty-body');
});

test('the empty state draws hc-hr\'s line icon when there is one and a Heroicon otherwise', function () {
    expect(Blade::render('<x-center-empty-state icon="check" title="Done" />'))->toContain('data-icon="check"')
        ->and(Blade::render('<x-center-empty-state icon="lock-closed" title="Locked" />'))->toContain('<svg')->not->toContain('data-icon=');
});

test('an error empty state is an assertive alert', function () {
    $root = emptyStateXPath(Blade::render('<x-center-empty-state variant="error" title="Could not load" />'))->query('//*[@data-ui-empty]')->item(0);

    expect($root->getAttribute('role'))->toBe('alert')
        ->and($root->getAttribute('aria-live'))->toBe('assertive')
        ->and($root->getAttribute('data-state'))->toBe('error');
});

test('every empty state icon is one size and weight, whichever set draws it', function () {
    foreach (['folder', 'newspaper'] as $icon) {
        $xpath = emptyStateXPath(Blade::render('<x-center-empty-state icon="'.$icon.'" title="Nothing here" />'));
        $wrap = explode(' ', $xpath->query('//*[@data-ui-empty-icon]')->item(0)->getAttribute('class'));
        $svg = explode(' ', $xpath->query('//*[@data-ui-empty-icon]/*[local-name()="svg"]')->item(0)->getAttribute('class'));

        // 36px on a 1.5 stroke, as Flux's outline icons; size-9! beats x-ic's own size-[1em].
        expect($wrap)->toContain('[&_svg]:size-9!', '[&_svg]:[stroke-width:1.5]')
            ->and(array_intersect($svg, ['size-9', 'size-9!']))->not->toBeEmpty();
    }
});
