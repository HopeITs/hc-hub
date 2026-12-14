<?php

use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Tracking\Enums\ResultType;
use Modules\Tracking\Models\Result;

test('the results framework and the monthly matrix show a loading skeleton region while they refresh', function () {
    $user = User::factory()->role('General Manager')->create();
    Result::factory()->create([
        'program_id' => Program::factory()->create()->id,
        'type' => ResultType::Impact,
    ]);

    $this->actingAs($user)->get(route('results.index'))
        ->assertOk()
        ->assertSee('data-loading-region', false)
        ->assertSee('data-ui-skeleton', false);

    $this->actingAs($user)->get(route('reports.monthly-matrix'))
        ->assertOk()
        ->assertSee('data-loading-region', false)
        ->assertSee('data-ui-skeleton', false);
});

test('the library page uses the shared button for more filters and record actions', function () {
    $user = User::factory()->role('General Manager')->create();

    // Targets is now a redirect into the indicator detail, so only the library page renders a list here.
    foreach (['indicator-library.index'] as $routeName) {
        $this->actingAs($user)->get(route($routeName))
            ->assertOk()
            ->assertSee('data-test="more-filters-button"', false)
            ->assertDontSee('class="dk-btn" x-on:click', false);
    }
});
