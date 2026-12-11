<?php

use App\Enums\StatusTone;
use App\Support\FluxMarkup;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
use Modules\Tracking\Enums\ResultType;
use Modules\Tracking\Enums\TaskStatus;

beforeEach(function () {
    View::share('errors', new ViewErrorBag);
});

test('the status chip draws each hub tone in hc-hr\'s shape, with its icon and label', function (StatusTone $tone, string $shape) {
    $html = Blade::render('<x-status :tone="$tone">Label</x-status>', ['tone' => $tone->value]);

    expect($html)->toContain('hc-chip hc-chip--'.$shape)
        ->and($html)->toContain('data-tone="'.$tone->value.'"')
        ->and($html)->toContain('<svg')
        ->and($html)->toContain('Label');
})->with([
    'active' => [StatusTone::Active, 'work'],
    'good' => [StatusTone::Good, 'done'],
    'warn' => [StatusTone::Warn, 'attn'],
    'neutral' => [StatusTone::Neutral, 'stop'],
    'critical' => [StatusTone::Critical, 'late'],
]);

test('the tag draws each hub tone in hc-hr\'s tag shape, without an icon unless one is given', function (StatusTone $tone, string $shape) {
    $plain = Blade::render('<x-tag :tone="$tone">Label</x-tag>', ['tone' => $tone]);
    $withIcon = Blade::render('<x-tag :tone="$tone" icon="clock">Label</x-tag>', ['tone' => $tone]);

    expect($plain)->toContain('hc-tag hc-tag--'.$shape)
        ->and($plain)->toContain('data-tone="'.$tone->value.'"')
        ->and($plain)->not->toContain('<svg')
        ->and($withIcon)->toContain('<svg');
})->with([
    'active' => [StatusTone::Active, 'ink'],
    'good' => [StatusTone::Good, 'soft'],
    'warn' => [StatusTone::Warn, 'line'],
    'neutral' => [StatusTone::Neutral, 'dashed'],
    'critical' => [StatusTone::Critical, 'late'],
]);

test('an unknown tone falls back to waiting on a chip and not started on a hub tag', function () {
    expect(Blade::render('<x-status tone="purple">Label</x-status>'))->toContain('hc-chip--wait')
        ->and(Blade::render('<x-tag tone="purple">Label</x-tag>'))->toContain('hc-tag--dashed');
});

test('the enum badge renders a status as a chip and any other enum as a tag', function () {
    $status = Blade::render('<x-ui.enum-badge :case="$case" />', ['case' => TaskStatus::Done]);
    $other = Blade::render('<x-ui.enum-badge :case="$case" />', ['case' => ResultType::cases()[0]]);

    expect($status)->toContain('hc-chip')->not->toContain('hc-tag')
        ->and($other)->toContain('hc-tag')->not->toContain('hc-chip');
});

test('the tone badge is a chip with an icon and a tag without one', function () {
    $chip = Blade::render('<x-ui.tone-badge tone="warn" icon="clock">Late</x-ui.tone-badge>');
    $tag = Blade::render('<x-ui.tone-badge tone="warn">Late</x-ui.tone-badge>');

    expect($chip)->toContain('hc-chip')->toContain('data-tone="warn"')
        ->and($tag)->toContain('hc-tag')->toContain('data-tone="warn"');
});

test('the hold chip renders through the warn status chip', function () {
    $html = Blade::render('<x-ui.hold-chip />');

    expect($html)->toContain('hc-chip hc-chip--attn')
        ->and($html)->toContain('data-tone="warn"')
        ->and($html)->toContain('data-test="on-hold-chip"')
        ->and($html)->toContain(e(__('proposals.on_hold_chip')));
});

test('the task status pill is a chip and its quiet form a tag', function () {
    $loud = (string) FluxMarkup::statusPill(TaskStatus::InProgress);
    $quiet = (string) FluxMarkup::statusPill(TaskStatus::InProgress, quiet: true);

    expect($loud)->toContain('hc-chip')
        ->and($quiet)->toContain('hc-tag hc-tag--'.TaskStatus::InProgress->tone()->hcTag());
});

test('the shapes are defined once and the desk pills read the same tone colours', function () {
    $chipCss = file_get_contents(resource_path('css/chip.css'));
    $deskCss = file_get_contents(resource_path('css/desk.css'));

    expect($chipCss)->toContain('@utility ui-chip')
        ->and($chipCss)->toContain('@utility ui-tag')
        ->and($deskCss)->toContain('@apply ui-chip')
        ->and($deskCss)->toContain('@apply ui-tag');

    foreach (StatusTone::cases() as $tone) {
        expect($deskCss)->toContain($tone->badgeClasses());
    }
});
