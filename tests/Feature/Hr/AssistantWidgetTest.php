<?php

use App\Jobs\RunAiPrompt;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Modules\Hr\Livewire\Assistant\Panel;

/**
 * The assistant's panel (hc-hr's widget), opened from the foot of the sidebar:
 * on every page while an AI provider is set, sharing one conversation with the assistant page.
 */
beforeEach(function () {
    config(['ai.default' => 'ollama', 'ai.models.default' => 'qwen3:8b', 'ai.models.fast' => 'qwen3:4b']);
    Queue::fake();
});

test('the launcher is on every page for an employee, and only while AI is set up', function () {
    $user = userWithRole('Team Member', insertHrEmployee());

    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('data-test="assistant-launcher"', false);

    config(['ai.default' => null]);
    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertDontSee('data-test="assistant-launcher"', false);
});

test('the launcher sits in the sidebar, and not on the assistant page itself', function () {
    $user = userWithRole('Team Member', insertHrEmployee());

    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
    $sidebar = substr($html, (int) strpos($html, 'data-side-nav'), (int) strpos($html, 'data-side-scrim') - (int) strpos($html, 'data-side-nav'));

    expect($sidebar)->toContain('data-test="assistant-launcher"')
        ->and(substr_count($html, 'data-test="assistant-launcher"'))->toBe(1);

    $this->actingAs($user)->get(route('hr.assistant'))->assertOk()->assertDontSee('data-test="assistant-launcher"', false);
});

test('a question asked in the panel is the same conversation on the assistant page', function () {
    $user = userWithRole('Team Member', insertHrEmployee());

    Livewire::actingAs($user)->test(Panel::class)
        ->set('question', 'How many leave days do I have left?')
        ->call('ask')
        ->assertHasNoErrors()
        ->assertSee('How many leave days do I have left?');

    Queue::assertPushed(RunAiPrompt::class);

    Livewire::actingAs($user)->test('hr::assistant.index')
        ->assertSee('How many leave days do I have left?');
});
