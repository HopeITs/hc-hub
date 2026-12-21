{{--
    The dialog of one request, opened by id. Included by ⚡index.blade.php;
    reads $showReviewModal and the computeds `current`, `currentNames` and
    `documents`. The body renders only while the dialog is open. Approve and
    reject show only to an approver who did not make the request
    (DisposalPolicy::approve); documents can be added and removed only while
    the request is pending, by whoever may request that disposal.
--}}
@use('Illuminate\Support\Number')

<x-ui.modal wire:model="showReviewModal" size="lg" :title="__('inventory.disposals.details.title', ['asset' => $this->current?->asset?->asset_tag])" :description="__('inventory.disposals.details.description')" close="closeReview" data-test="disposal-modal">
    @if ($showReviewModal && ($disposal = $this->current) !== null)
        @php
            $muted = 'text-secondary-medium dark:text-ink-muted';
            $names = $this->currentNames;
            $price = $disposal->priceFor(auth()->user());
            $canApprove = $disposal->isPending() && auth()->user()->can('approve', $disposal);
            $canAttach = $disposal->isPending() && auth()->user()->can('attachFile', $disposal);
            $viewable = [\App\Enums\FileType::Jpg, \App\Enums\FileType::Png, \App\Enums\FileType::Pdf];
            $buyer = $disposal->buyer_name ?? $disposal->buyerEmployee?->name;
        @endphp

        <div class="flex flex-col gap-4">
            @error('decide')
                <x-ui.alert tone="danger" data-test="decide-refusal">{{ $message }}</x-ui.alert>
            @enderror

            <dl class="grid gap-x-4 gap-y-3 @2xl/modal:grid-cols-2" data-test="disposal-details">
                <div><dt class="type-label">{{ __('inventory.disposals.details.type') }}</dt><dd>{{ $disposal->type->label() }} <x-tag tone="neutral">{{ $disposal->status->label() }}</x-tag></dd></div>
                <div><dt class="type-label">{{ __('inventory.disposals.details.requester') }}</dt><dd dir="auto">{{ $names[$disposal->requested_by] ?? '—' }}</dd></div>
                <div class="@2xl/modal:col-span-2"><dt class="type-label">{{ __('inventory.disposals.details.reason') }}</dt><dd class="whitespace-pre-line" dir="auto">{{ $disposal->reason }}</dd></div>
                <div><dt class="type-label">{{ __('inventory.disposals.details.requested_at') }}</dt><dd dir="ltr">{{ $disposal->created_at?->translatedFormat(__('formats.date')) }}</dd></div>
                @if ($price !== null)
                    <div><dt class="type-label">{{ __('inventory.disposals.details.price') }}</dt><dd class="tabular-nums" dir="ltr" data-test="disposal-price">{{ number_format((float) $price['amount'], 2) }} {{ $price['currency'] }}</dd></div>
                @endif
                @if ($buyer !== null)
                    <div><dt class="type-label">{{ __('inventory.disposals.details.buyer') }}</dt><dd dir="auto">{{ $buyer }}</dd></div>
                @endif
                @unless ($disposal->isPending())
                    <div><dt class="type-label">{{ __('inventory.disposals.details.decided_by') }}</dt><dd dir="auto">{{ $names[$disposal->decided_by] ?? '—' }}</dd></div>
                    <div><dt class="type-label">{{ __('inventory.disposals.details.decided_at') }}</dt><dd dir="ltr">{{ $disposal->decided_at?->translatedFormat(__('formats.date')) }}</dd></div>
                    @if ($disposal->decision_note !== null)
                        <div class="@2xl/modal:col-span-2"><dt class="type-label">{{ __('inventory.disposals.details.decision_note') }}</dt><dd class="whitespace-pre-line" dir="auto">{{ $disposal->decision_note }}</dd></div>
                    @endif
                @endunless
            </dl>

            <section class="flex flex-col gap-2" data-test="disposal-documents">
                <h3 class="type-label">{{ __('inventory.disposals.files.heading') }}</h3>

                @if ($this->reviewDocuments->isEmpty())
                    <p class="text-sm {{ $muted }}">{{ __('inventory.disposals.files.empty') }}</p>
                @else
                    <ul class="flex flex-col gap-1">
                        @foreach ($this->reviewDocuments as $file)
                            <li class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm" wire:key="document-{{ $file->id }}">
                                <flux:icon.paper-clip variant="micro" class="size-4 shrink-0" aria-hidden="true" />
                                @can('viewFiles', $disposal)
                                    <a class="min-w-0 break-all underline" dir="auto" href="{{ route('inventory.disposals.files.download', [$disposal->id, $file->id]) }}" data-test="document-link">{{ $file->original_name }}</a>
                                @else
                                    <span class="min-w-0 break-all" dir="auto">{{ $file->original_name }}</span>
                                @endcan
                                @if (in_array($file->type, $viewable, true) && auth()->user()?->can('viewFiles', $disposal))
                                    <a class="text-xs underline" href="{{ route('inventory.disposals.files.download', [$disposal->id, $file->id, 'view' => 1]) }}" target="_blank" rel="noopener">{{ __('inventory.disposals.files.preview') }}</a>
                                @endif
                                @if ($file->size !== null)
                                    <span class="text-xs tabular-nums {{ $muted }}">{{ Number::fileSize($file->size, precision: 1) }}</span>
                                @endif
                                @if ($canAttach)
                                    <x-button variant="ghost" size="sm" icon="trash" wire:click="removeDocument({{ $file->id }})" wire:confirm="{{ __('inventory.disposals.files.confirm_remove') }}" target="removeDocument" :aria-label="__('inventory.disposals.files.remove', ['name' => $file->original_name])" data-test="remove-document" />
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($canAttach)
                    <div class="flex flex-col gap-2" data-test="add-document">
                        <x-ui.form-file wire:model="reviewUpload" :label="__('inventory.disposals.files.add')" :types="__('inventory.disposals.files.types')" :max-size="__('inventory.disposals.files.max_size')" />
                        <div>
                            <x-button variant="outline" icon="arrow-up-tray" wire:click="attachDocument" target="attachDocument" data-test="submit-document">{{ __('inventory.disposals.files.upload') }}</x-button>
                        </div>
                    </div>
                @elseif (! $disposal->isPending())
                    <p class="text-xs {{ $muted }}" data-test="documents-locked">{{ __('inventory.disposals.files.locked') }}</p>
                @endif
            </section>

            @if ($canApprove)
                <x-ui.form-textarea wire:model="note" :label="__('inventory.disposals.decide.note')" :help="__('inventory.disposals.decide.note_help')" rows="3" maxlength="2000" data-test="decide-note" />
            @elseif ($disposal->isPending() && $disposal->requested_by === (int) auth()->id() && auth()->user()->can('inventory.approve-disposal'))
                <x-ui.alert tone="info" data-test="own-request">{{ __('inventory.disposals.details.own_request') }}</x-ui.alert>
            @endif
        </div>

        <x-slot:actions>
            @if ($canApprove)
                <x-button variant="danger" wire:click="reject({{ $disposal->id }})" target="reject" data-test="reject-disposal">{{ __('inventory.disposals.actions.reject') }}</x-button>
                <x-button variant="primary" wire:click="approve({{ $disposal->id }})" target="approve" data-test="approve-disposal">{{ __('inventory.disposals.actions.approve') }}</x-button>
            @endif
        </x-slot:actions>
    @endif
</x-ui.modal>
