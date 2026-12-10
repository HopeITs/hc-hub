<?php

use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Enums\ContractStatus;
use Modules\Tracking\Enums\TaskStatus;
use Modules\Tracking\Models\Task;

/*
| hc-hr's own components, moved into the hub with their names (UI unification,
| component port), and the first Tracking page built on them behind
| UI_SWITCH_TRACKING.
*/

test('the button draws hc-hr\'s variants, and an add is the red square that opens to show its words', function () {
    expect(Blade::render('<x-button wire:click="save">Save</x-button>'))
        ->toContain('hc-btn hc-btn--primary')
        ->toContain('wire:target="save"')
        ->toContain('hc-spin');

    expect(Blade::render('<x-button variant="outline" size="sm" href="/x">Open</x-button>'))
        ->toContain('<a href="/x"')
        ->toContain('hc-btn--outline hc-btn--sm');

    expect(Blade::render('<x-button icon="plus" :loading="false">Add task</x-button>'))
        ->toContain('hc-btn--add hc-btn--reveal')
        ->toContain('<span class="hc-reveal-label">Add task</span>')
        ->not->toContain('hc-spin');
});

test('a status is told by its shape and words, from a tone or a status enum', function () {
    expect(Blade::render('<x-status tone="work" label="Running" />'))
        ->toContain('hc-chip hc-chip--work')
        ->toContain('Running');

    $case = ContractStatus::cases()[0];

    expect(Blade::render('<x-status :status="$case" />', ['case' => $case]))
        ->toContain('hc-chip--'.$case->tone()->value)
        ->toContain(e($case->label()));
});

test('a tag and a card render hc-hr\'s shapes', function () {
    expect(Blade::render('<x-tag variant="late">Late</x-tag>'))->toContain('hc-tag hc-tag--late')->toContain('<svg');
    expect(Blade::render('<x-card title="Leave">Body</x-card>'))->toContain('rounded-surface border border-line-soft bg-card')->toContain('Leave');
});

test('the task board moves onto hc-hr components only while its switch is on', function () {
    $user = User::factory()->role('General Manager')->create();
    Task::factory()->count(2)->create(['status' => TaskStatus::Todo]);
    $board = fn (): string => Livewire::actingAs($user)->test('tracking::tasks.index')->set('view', 'board')->html();

    config(['ui-switch.tracking' => false]);
    expect($board())->toContain('uppercase')->not->toContain('hc-btn--add');

    config(['ui-switch.tracking' => true]);
    $html = $board();
    expect($html)
        ->toContain('hc-btn--add hc-btn--reveal')
        ->toContain('rounded-surface border border-line-soft bg-card shadow-e1')
        ->toMatch('/data-test="task-board-count-'.preg_quote(TaskStatus::Todo->value, '/').'">2</')
        ->not->toContain('h-1 w-full shrink-0');
});

test('the gantt toolbar uses hc-hr\'s tabs and buttons only while the Tracking switch is on', function () {
    $render = fn (): string => Blade::render('<x-ui.gantt :payload="$payload" />', ['payload' => ['rows' => [], 'links' => []]]);

    config(['ui-switch.tracking' => false]);
    expect($render())->not->toContain('data-test="gantt-today"')->toContain('bg-secondary-dark text-white shadow-sm');

    config(['ui-switch.tracking' => true]);
    expect($render())
        ->toContain('hc-btn hc-btn--quiet hc-btn--sm')
        ->toContain('data-test="gantt-today"')
        ->toContain('data-test="gantt-export"')
        ->toContain('bg-card text-ink shadow-e1')
        ->not->toContain('bg-secondary-dark text-white shadow-sm');
});
