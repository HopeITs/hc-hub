<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Core\Models\Program;
use Modules\Hr\Livewire\Concerns\Recruitment\AuthorizesRecruitment;
use Modules\Hr\Models\RecruitmentEvaluationIndicator;
use Modules\Hr\Support\Recruitment\ActivityLogger;

/*
 * HR's catalogue of candidate evaluation indicators: the marks a reviewer
 * gives an interviewed candidate (green, red or not observed, with a note).
 * Which of them apply to a candidate depends on the position
 * (RecruitmentEvaluationIndicators). An indicator is renamed, reordered or
 * switched off here, never deleted, so old evaluations keep their labels.
 */
new #[Layout('layouts::desk'), Title('hr_recruitment.hub.titles.evaluation_indicators')] class extends Component
{
    use AuthorizesRecruitment;

    #[Locked]
    public ?int $editingId = null;

    public string $labelEn = '';

    public string $labelAr = '';

    public string $scope = 'general';

    public ?int $programId = null;

    public int $sortOrder = 0;

    public bool $active = true;

    public function mount(): void
    {
        $this->requirePermission('recruitment-indicators.manage');
    }

    public function edit(int $id): void
    {
        $this->requirePermission('recruitment-indicators.manage');
        $indicator = RecruitmentEvaluationIndicator::query()->findOrFail($id);
        $this->resetErrorBag();
        $this->editingId = $indicator->id;
        $this->labelEn = $indicator->label_en;
        $this->labelAr = $indicator->label_ar;
        $this->scope = $indicator->scope;
        $this->programId = $indicator->program_id;
        $this->sortOrder = $indicator->sort_order;
        $this->active = $indicator->is_active;
    }

    public function startNew(): void
    {
        $this->requirePermission('recruitment-indicators.manage');
        $this->reset('editingId', 'labelEn', 'labelAr', 'scope', 'programId', 'sortOrder', 'active');
        $this->resetErrorBag();
    }

    public function save(ActivityLogger $activity): void
    {
        $this->requirePermission('recruitment-indicators.manage');
        $this->labelEn = trim($this->labelEn);
        $this->labelAr = trim($this->labelAr);

        $rules = [
            'labelEn' => ['required', 'string', 'max:255'],
            'labelAr' => ['required', 'string', 'max:255'],
            'sortOrder' => ['required', 'integer', 'between:0,1000000'],
            'active' => ['required', 'boolean'],
        ];

        if ($this->editingId === null) {
            $rules['scope'] = ['required', Rule::in(RecruitmentEvaluationIndicator::SCOPES)];
            $rules['programId'] = ['exclude_unless:scope,programme', 'required', 'integer', 'exists:programs,id'];
        }

        $validated = $this->validate($rules);
        $actor = $this->viewer();

        DB::transaction(function () use ($validated, $activity, $actor): void {
            $indicator = $this->editingId === null
                ? new RecruitmentEvaluationIndicator([
                    'key' => (string) Str::uuid(),
                    'scope' => $validated['scope'],
                    'program_id' => $validated['programId'] ?? null,
                ])
                : RecruitmentEvaluationIndicator::query()->lockForUpdate()->findOrFail($this->editingId);

            $indicator->fill([
                'label_en' => $validated['labelEn'],
                'label_ar' => $validated['labelAr'],
                'sort_order' => $validated['sortOrder'],
                'is_active' => $validated['active'],
            ]);

            $before = $indicator->exists ? $indicator->getRawOriginal() : [];
            $changes = $indicator->getDirty();

            if ($changes !== []) {
                $indicator->save();
                $activity->log('recruitment_evaluation_indicator.saved', subject: $indicator, causer: $actor, properties: [
                    'before' => array_intersect_key($before, $changes),
                    'after' => $changes,
                ], logName: 'recruitment-evaluation-indicators');
            }
        });

        $this->startNew();
        $this->toast(__('hr_recruitment.evaluation_indicators.saved'));
    }
};
?>

@php
    $t = fn (string $key): string => __('hr_recruitment.evaluation_indicators.'.$key);
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $indicators = RecruitmentEvaluationIndicator::query()->with('program:id,name')->orderBy('sort_order')->orderBy('id')->get();
    $programmes = Program::query()->orderBy('name')->get(['id', 'name']);
@endphp

<div class="mx-auto max-w-4xl space-y-6 p-4 sm:p-6">
    <header class="flex flex-wrap items-end justify-between gap-3">
        <flux:heading size="xl" level="1">{{ $t('catalogue') }}</flux:heading>
        <a href="{{ route('hr.recruitment.indicator-rules') }}" wire:navigate class="text-sm font-semibold underline-offset-4 hover:underline">{{ __('hr_recruitment.hub.titles.indicator_rules') }}</a>
    </header>

    <x-ui.panel :title="$editingId === null ? $t('new') : $t('edit')" :clip="false">
        <form wire:submit="save" class="grid gap-4 p-4 sm:grid-cols-2">
            <x-ui.form-input wire:model="labelEn" :label="$t('label_en')" maxlength="255" dir="ltr" required />
            <x-ui.form-input wire:model="labelAr" :label="$t('label_ar')" maxlength="255" dir="rtl" required />
            <x-ui.form-input wire:model="sortOrder" type="number" min="0" :label="$t('sort_order')" required />
            @if ($editingId === null)
                <x-ui.form-select wire:model.live="scope" :label="$t('scope')" required>
                    @foreach (RecruitmentEvaluationIndicator::SCOPES as $option)
                        <option value="{{ $option }}">{{ $t('scopes.'.$option) }}</option>
                    @endforeach
                </x-ui.form-select>
                @if ($scope === 'programme')
                    <x-ui.form-select wire:model="programId" :label="$t('scopes.programme')" required>
                        <option value=""></option>
                        @foreach ($programmes as $programme)
                            <option value="{{ $programme->id }}">{{ $programme->name }}</option>
                        @endforeach
                    </x-ui.form-select>
                @endif
            @endif
            <label class="flex items-center gap-2 text-sm sm:col-span-2">
                <input type="checkbox" wire:model="active" class="size-4">
                {{ $t('active') }}
            </label>
            <div class="flex flex-wrap gap-2 sm:col-span-2">
                <x-ui.button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="save">{{ $t('save') }}</x-ui.button>
                @if ($editingId !== null)
                    <x-ui.button type="button" tone="secondary" wire:click="startNew">{{ $t('new') }}</x-ui.button>
                @endif
            </div>
        </form>
    </x-ui.panel>

    <x-ui.panel :title="$t('title')">
        <ul class="divide-y divide-panel-border">
            @foreach ($indicators as $indicator)
                <li wire:key="catalogue-{{ $indicator->id }}" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <div class="min-w-0">
                        <span class="font-medium" dir="auto">{{ $indicator->label() }}</span>
                        <span class="text-sm {{ $muted }}">{{ $t('scopes.'.$indicator->scope) }} {{ $indicator->program?->name }} · {{ $indicator->sort_order }}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <x-ui.tag :tone="$indicator->is_active ? \App\Enums\StatusTone::Good : \App\Enums\StatusTone::Neutral">{{ $t($indicator->is_active ? 'active' : 'inactive') }}</x-ui.tag>
                        <x-ui.button type="button" size="sm" tone="ghost" wire:click="edit({{ $indicator->id }})">{{ $t('edit') }}</x-ui.button>
                    </div>
                </li>
            @endforeach
        </ul>
    </x-ui.panel>
</div>
