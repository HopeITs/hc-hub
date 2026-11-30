<?php

use Illuminate\Support\Facades\Blade;

test('the empty state renders a larger icon, a title, a help line and a primary action', function () {
    $html = Blade::render(<<<'BLADE'
        <x-ui.empty-state icon="inbox" heading="No tasks yet" body="Add the first task to start.">
            <x-slot:action><button type="button">Add task</button></x-slot:action>
        </x-ui.empty-state>
        BLADE);

    expect($html)->toContain('size-14')
        ->and($html)->toContain('size-6')
        ->and($html)->toContain('No tasks yet')
        ->and($html)->toContain('Add the first task to start.')
        ->and($html)->toContain('Add task');
});

test('the empty state omits the help line when no body is given', function () {
    $html = Blade::render('<x-ui.empty-state icon="check" heading="All done" />');

    expect($html)->toContain('All done')
        ->and($html)->not->toContain('<p class="text-sm');
});
