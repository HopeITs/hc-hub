<?php

use App\Notifications\Delivery\ReceivableModules;
use Modules\Core\Models\User;

/*
| A module whose view permission is a list (config notifications.view_permissions)
| is receivable with any one of them, as RecipientFilter sends it.
*/

test('a module with a list of view permissions is receivable with any one of them', function () {
    $fundedViewer = userWithRole('Team Member');
    $nobody = User::factory()->create();

    expect(config('notifications.view_permissions.locations'))->toBe(['proposals.view', 'proposals.view-funded'])
        ->and($fundedViewer->can('proposals.view'))->toBeFalse()
        ->and(app(ReceivableModules::class)->receives($fundedViewer, 'locations'))->toBeTrue()
        ->and(app(ReceivableModules::class)->for($fundedViewer))->toContain('locations', 'report-templates')
        ->and(app(ReceivableModules::class)->receives($nobody, 'locations'))->toBeFalse();
});
