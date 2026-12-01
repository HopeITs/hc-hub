{{-- Save bar: change count, review of changes, reset and save. Part of the rules page; reads its variables. --}}
<div class="sticky bottom-4 z-10 {{ $card }} px-5 py-4 sm:px-6">
    <div x-cloak x-show="showChanges && changes.length" x-collapse class="mb-3">
        <ul class="max-h-48 space-y-1 overflow-y-auto text-small text-neutral-800">
            <template x-for="(line, i) in changes" :key="i">
                <li class="flex items-start gap-2"><span aria-hidden="true" class="mt-1.5 size-1.5 shrink-0 rounded-round bg-neutral-800"></span><span x-text="line" dir="auto"></span></li>
            </template>
        </ul>
    </div>

    <div class="flex items-center justify-between gap-3">
        <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
            <p class="inline-flex items-center gap-2 text-body font-semibold" aria-live="polite"
               :class="changes.length ? 'text-secondary-dark dark:text-ink' : 'text-secondary-medium dark:text-ink-muted'">
                <span aria-hidden="true" class="size-2 rounded-full" :class="changes.length ? 'bg-primary' : 'bg-neutral-300'"></span>
                <span x-text="ui.changes[Math.min(changes.length, 40)]">{{ $t('no_changes') }}</span>
            </p>
            <span x-cloak x-show="changes.length" class="flex items-center gap-3 text-small">
                <x-ui.button tone="ghost" size="sm" x-on:click="showChanges = ! showChanges" x-bind:aria-expanded="showChanges"><span x-text="showChanges ? @js($t('hide_changes')) : @js($t('show_changes'))">{{ $t('show_changes') }}</span></x-ui.button>
                <x-ui.button tone="ghost" size="sm" x-on:click="discard()">{{ $t('discard') }}</x-ui.button>
            </span>
            @if ($customised)
                <span x-show="! changes.length && ! confirmingReset" class="text-small">
                    <x-ui.button tone="ghost" size="sm" x-on:click="confirmingReset = true">{{ $t('reset') }}</x-ui.button>
                </span>
                <span x-cloak x-show="confirmingReset" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-small" role="group" aria-label="{{ $t('reset') }}">
                    <span class="text-neutral-800">{{ $t('reset_confirm') }}</span>
                    <x-ui.button tone="danger" size="sm" wire:click="resetToDefaults" wire:loading.attr="disabled" wire:target="resetToDefaults" x-on:click="confirmingReset = false">{{ $t('confirm_reset') }}</x-ui.button>
                    <x-ui.button tone="ghost" size="sm" x-on:click="confirmingReset = false">{{ $t('cancel') }}</x-ui.button>
                </span>
            @endif
            <p x-cloak x-show="changes.length" class="hidden basis-full text-small text-secondary-medium dark:text-ink-muted sm:block">{{ $t('form_hint') }}</p>
        </div>

        <x-ui.button type="submit" tone="primary" :loading="false" wire:target="save" class="shrink-0 disabled:cursor-not-allowed disabled:opacity-50" x-bind:disabled="! changes.length">{{ $t('save') }}</x-ui.button>
    </div>
</div>
