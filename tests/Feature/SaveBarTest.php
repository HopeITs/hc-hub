<?php

use Illuminate\Support\Facades\Blade;

test('the save bar renders its actions and always carries the unsaved guard for its form', function () {
    $quote = chr(92).'u0022';
    $html = Blade::render('<x-ui.save-bar :watch="[\'form\', \'tiers\']"><button type="submit">Save</button></x-ui.save-bar>');

    expect($html)
        ->toContain('sticky bottom-0')
        ->toContain('<button type="submit">Save</button>')
        ->toContain('data-unsaved-guard')
        ->toContain("unsavedGuard(JSON.parse('[{$quote}form{$quote},{$quote}tiers{$quote}]'))");
});

test('the save bar guards exactly the properties it is given', function () {
    $quote = chr(92).'u0022';
    $html = Blade::render('<x-ui.save-bar :watch="[\'rolePermissionIds\']"><span>Save</span></x-ui.save-bar>');

    expect($html)
        ->toContain("unsavedGuard(JSON.parse('[{$quote}rolePermissionIds{$quote}]'))")
        ->not->toContain("{$quote}form{$quote}");
});

test('a keyed save bar starts a new baseline per record and rebases on an in-page save', function () {
    $html = Blade::render('<x-ui.save-bar :watch="[\'userRoleIds\']" key="user-7"><span>Save</span></x-ui.save-bar>');

    expect($html)
        ->toContain('data-unsaved-key="user-7"')
        ->toContain('wire:key="unsaved-guard-user-7"')
        ->toContain('x-on:unsaved-saved.window="rebase()"');
});
