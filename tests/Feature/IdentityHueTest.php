<?php

use Symfony\Component\Finder\Finder;

/**
 * hc-hr's identity rule (UI unification phase 2, decision D14): a status or a
 * state is told apart by icon, words and fill shape, never by hue, so no view
 * may paint with a colour family outside the brand red and the neutrals.
 * Ported from hc-hr's IdentityComponentsTest; resources/css/ui-hr.css turns
 * any such utility into a neutral anyway, this keeps new ones from appearing.
 */
test('no view uses a hue outside the identity', function () {
    $offenders = [];

    $finder = Finder::create()->files()->name('*.php')
        ->in([resource_path('views'), ...glob(base_path('modules/*/resources/views'), GLOB_ONLYDIR)]);

    foreach ($finder as $file) {
        if (preg_match_all('/[\w:!\[\]-]*-(?:emerald|amber|green|yellow|blue)-\d{2,3}\b/', $file->getContents(), $matches)) {
            $offenders[str_replace('\\', '/', $file->getRealPath())] = array_values(array_unique($matches[0]));
        }
    }

    expect($offenders)->toBe([], 'Status and state are icon + words + fill shape: use the identity tokens (ink, line, surface, status-*).');
});
