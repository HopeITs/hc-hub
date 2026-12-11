<?php

/*
 * public/.htaccess is the live server's only say over compression and caching (phase 9 of
 * docs/hub-unification/08-ui-unification.md): without them a slow link re-downloads every
 * stylesheet, script and font on each page.
 */

test('the live server compresses text responses', function () {
    expect(file_get_contents(public_path('.htaccess')))
        ->toContain('<IfModule mod_deflate.c>')
        ->toMatch('/AddOutputFilterByType DEFLATE [^\n]*text\/html[^\n]*text\/css[^\n]*application\/javascript/');
});

test('the live server lets browsers keep the hashed build files for a year, and nothing else', function () {
    $htaccess = file_get_contents(public_path('.htaccess'));

    expect($htaccess)->toContain('<IfModule mod_headers.c>')
        ->toContain('<If "%{REQUEST_URI} =~ m#^/build/assets/#">')
        ->toContain('Header set Cache-Control "public, max-age=31536000, immutable"')
        ->and(substr_count($htaccess, 'immutable'))->toBe(1);
});
