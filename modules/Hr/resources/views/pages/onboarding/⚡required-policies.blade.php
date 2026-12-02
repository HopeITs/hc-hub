<?php

use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Models\PolicyDocument;
use Modules\Hr\Support\Employees\HrAccess;
use Modules\Hr\Support\Journeys\PolicyAcknowledgements;

/*
 * HR chooses which policy documents a new volunteer must read and agree to,
 * and of which kind (a policy to agree to, or a document made by another
 * team, such as the Media guideline, that is only reviewed). HR roles and the
 * administrators only, checked on mount and on every action.
 */
new #[Layout('layouts::desk'), Title('hr_onboarding.required_policies.title')] class extends Component {
    public function mount(): void
    {
        $this->authorizeHr();
    }

    /** @return Collection<int, PolicyDocument> */
    #[Computed]
    public function documents(): Collection
    {
        $this->authorizeHr();

        return PolicyDocument::query()->orderBy('title')->get();
    }

    public function setRequired(int $documentId, bool $required, PolicyAcknowledgements $policies): void
    {
        $this->authorizeHr();

        $saved = $policies->setRequired(PolicyDocument::query()->findOrFail($documentId), $required);

        unset($this->documents);
        Flux::toast(variant: $saved ? 'success' : 'danger', text: __($saved ? 'hr_onboarding.required_policies.saved' : 'hr_onboarding.required_policies.no_text'));
    }

    /** policy (read and agreed) or review (made by another team, only reviewed). */
    public function setKind(int $documentId, string $kind, PolicyAcknowledgements $policies): void
    {
        $this->authorizeHr();

        $policies->setKind(PolicyDocument::query()->findOrFail($documentId), $kind);

        unset($this->documents);
        Flux::toast(variant: 'success', text: __('hr_onboarding.required_policies.saved'));
    }

    private function authorizeHr(): void
    {
        $user = Auth::user();

        abort_unless($user !== null && $user->can('employees.update') && (HrAccess::isHr($user) || HrAccess::isSuperAdmin($user)), 403);
    }
};
?>

@php
    $documents = $this->documents;
    $muted = 'text-secondary-medium dark:text-ink-muted';
@endphp

<section class="flex flex-col gap-5" data-required-policies>
    <x-ui.detail-header :breadcrumbs="[['label' => __('hr_onboarding.required_policies.title')]]" :title="__('hr_onboarding.required_policies.title')" :subtitle="__('hr_onboarding.required_policies.lead')" />

    <x-ui.panel :title="__('hr_onboarding.required_policies.title')" :count="$documents->count()">
        @if ($documents->isEmpty())
            <p class="p-4 text-sm {{ $muted }}">{{ __('hr_onboarding.required_policies.none') }}</p>
        @else
            <ul class="divide-y divide-secondary-soft dark:divide-line">
                @foreach ($documents as $document)
                    <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" wire:key="document-{{ $document->id }}" data-policy-document="{{ $document->id }}">
                        <span class="min-w-0">
                            <span class="font-semibold" dir="auto">{{ $document->title }}</span>
                            @if ($document->read_status !== \Modules\Hr\Models\PolicyDocument::READY)
                                <span class="block text-xs {{ $muted }}" data-read-status="{{ $document->read_status }}">{{ __('hr_policies.status.'.$document->read_status) }}@if ($document->read_error) · {{ __('hr_policies.error.'.$document->read_error) }}@endif</span>
                            @endif
                        </span>
                        <span class="flex flex-wrap items-center gap-3">
                            <flux:checkbox :checked="$document->required_for_onboarding" :disabled="! $document->required_for_onboarding && ! $document->hasText()" wire:click="setRequired({{ $document->id }}, {{ $document->required_for_onboarding ? 'false' : 'true' }})" :label="__('hr_onboarding.required_policies.required')" />
                            @if ($document->required_for_onboarding)
                                @foreach (\Modules\Hr\Models\PolicyDocument::KINDS as $kind)
                                    <x-ui.button size="sm" :tone="$document->onboarding_kind === $kind ? 'primary' : 'secondary'" wire:click="setKind({{ $document->id }}, '{{ $kind }}')" data-test="kind-{{ $kind }}">{{ __('hr_onboarding.required_policies.kinds.'.$kind) }}</x-ui.button>
                                @endforeach
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-ui.panel>
</section>
