<?php

use Modules\Core\Models\User;

/**
 * The opening <html> tag of a rendered page.
 */
function openingHtmlTag(string $html): string
{
    preg_match('/<html\b[^>]*>/i', $html, $matches);

    return $matches[0] ?? '';
}

test('the application layout leaves light or dark to the stored or system appearance', function () {
    $this->actingAs(User::factory()->role('Team Member')->create());

    $html = $this->get(route('dashboard'))->assertOk()->getContent();

    expect(openingHtmlTag($html))->toBe('<html lang="en" dir="ltr" class="ui-hr">');
});

test('the sign-in layout leaves light or dark to the stored or system appearance', function () {
    $html = $this->get(route('login'))->assertOk()->getContent();

    expect(openingHtmlTag($html))->toBe('<html lang="en" dir="ltr" class="ui-hr">');
});

test('error pages leave light or dark to the stored or system appearance', function () {
    $html = (string) $this->view('errors.404');

    expect(openingHtmlTag($html))->toBe('<html lang="en" dir="ltr" class="ui-hr">');
});

test('the top bar switches light and dark from one row of the account menu, not from the bar, as in hc-hr', function () {
    $this->actingAs(User::factory()->role('Team Member')->create());

    $response = $this->get(route('dashboard'))->assertOk();

    $document = new DOMDocument;
    $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);

    $header = $xpath->query('//*[@data-desk-top-bar]')->item(0);
    $toggles = $xpath->query('.//*[@data-theme-toggle]', $header);

    expect($toggles)->toHaveCount(1)
        ->and($toggles->item(0)->nodeName)->toBe('button')
        ->and(trim($toggles->item(0)->textContent))->toBe('Appearance')
        ->and($xpath->query('ancestor::*[@data-user-menu]', $toggles->item(0)))->toHaveCount(1)
        ->and($xpath->query('.//*[@data-desk-tools]//*[@data-theme-toggle]', $header))->toHaveCount(0)
        ->and($toggles->item(0)->getAttribute('x-on:click'))->toBe('hcToggleAppearance()')
        ->and($xpath->query('ancestor::ui-dropdown', $toggles->item(0)))->toHaveCount(0);
});

test('the theme button is labelled in arabic', function () {
    $this->actingAs(User::factory()->role('Team Member')->create(['locale' => 'ar']));

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertSee('<strong>المظهر</strong>', false);
});
