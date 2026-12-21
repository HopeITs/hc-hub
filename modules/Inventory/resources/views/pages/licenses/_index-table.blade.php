{{--
    The licences register's table. Included by ⚡index.blade.php; reads
    $licenses (the paginator) and $hasFilters. Every licence shown is one the
    viewer manages, so each row has the pencil and the key button. The key is
    not in the page: "Show key" asks the server for that one key (revealKey,
    renderless) and Alpine shows it with a copy button, then forgets it after
    60 seconds, on "Hide key" or on any later re-render of the page.
--}}
@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    // Shown only while the rows are stacked (phones), where the table head is hidden.
    $stackedLabel = '@3xl:hidden me-1 text-xs '.$muted;
    $programNames = \Modules\Core\Models\Program::namesById();
    $today = now()->startOfDay();
    $soonLimit = $today->addDays(30);
@endphp

@if ($licenses->isEmpty())
    @if ($hasFilters)
        <x-center-empty-state variant="filtered" icon="magnifying-glass" :title="__('inventory.licenses.no_matches')" :description="__('common.change_the_search_or_filters_and_try_again')">
            <x-slot:action>
                <x-button variant="primary" icon="arrow-path" wire:click="clearFilters">{{ __('common.reset_filters') }}</x-button>
            </x-slot:action>
        </x-center-empty-state>
    @else
        <x-center-empty-state icon="inbox" :title="__('inventory.licenses.empty.heading')" :description="__('inventory.licenses.empty.body')" />
    @endif
@else
    <x-ui.data-table loading-target="search,product,type,expiry,needed,program,city,gotoPage,nextPage,previousPage,clearFilters" :caption="__('inventory.licenses.title')">
        <x-slot:head>
            <th>{{ __('inventory.licenses.columns.product') }}</th>
            <th>{{ __('inventory.licenses.columns.expires_at') }}</th>
            <th>{{ __('inventory.licenses.columns.holder') }}</th>
            <th>{{ __('inventory.licenses.columns.device') }}</th>
            <th>{{ __('inventory.licenses.columns.location') }}</th>
            <th>{{ __('inventory.licenses.columns.needed') }}</th>
            <th>{{ __('inventory.licenses.columns.key') }}</th>
            <th><span class="sr-only">{{ __('common.actions') }}</span></th>
        </x-slot:head>

        @foreach ($licenses as $license)
            @php
                $holderName = $license->holderName();
                $programName = $license->program_id === null ? null : ($programNames[$license->program_id] ?? null);
            @endphp
            <tr wire:key="license-{{ $license->id }}" data-license="{{ $license->id }}">
                <td>
                    <span class="block font-semibold" dir="auto">{{ $license->product }}</span>
                    @if ($license->type !== null)
                        <span class="block text-xs {{ $muted }}" dir="auto">{{ $license->type }}</span>
                    @endif
                </td>
                <td>
                    @if ($license->expires_at !== null)
                        <span class="block whitespace-nowrap tabular-nums" dir="ltr">{{ $license->expires_at->toDateString() }}</span>
                        @if ($license->expires_at->lt($today))
                            <x-tag tone="critical">{{ __('inventory.licenses.status.expired') }}</x-tag>
                        @elseif ($license->expires_at->lte($soonLimit))
                            <x-tag tone="warn">{{ __('inventory.licenses.status.soon') }}</x-tag>
                        @endif
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td dir="auto" @class(['@max-3xl:hidden' => $holderName === null])>
                    @if ($holderName !== null)
                        <span class="{{ $stackedLabel }}">{{ __('inventory.licenses.columns.holder') }}</span>
                        {{ $holderName }}
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td @class(['@max-3xl:hidden' => $license->asset === null])>
                    @if ($license->asset !== null)
                        <span class="{{ $stackedLabel }}">{{ __('inventory.licenses.columns.device') }}</span>
                        <span class="whitespace-nowrap" dir="ltr">{{ $license->asset->asset_tag }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td @class(['@max-3xl:hidden' => $license->city === null && $programName === null])>
                    @if ($license->city !== null)
                        <span class="block" dir="auto">{{ $license->city->name }}</span>
                    @endif
                    @if ($programName !== null)
                        <span class="block text-xs {{ $muted }}" dir="auto">{{ $programName }}</span>
                    @endif
                    @if ($license->city === null && $programName === null)
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>
                    <span @class([$muted => ! $license->is_needed])>{{ $license->is_needed ? __('common.yes') : __('common.no') }}</span>
                </td>
                <td
                    x-data="{
                        key: null,
                        busy: false,
                        timer: null,
                        off: null,
                        async show() {
                            if (this.busy) { return }
                            this.busy = true
                            try {
                                const revealed = await $wire.revealKey({{ $license->id }})
                                this.key = revealed || null
                                clearTimeout(this.timer)
                                if (this.key) { this.timer = setTimeout(() => this.hide(), 60000) }
                            } catch (error) {
                                this.key = null
                            } finally {
                                this.busy = false
                            }
                        },
                        hide() { this.key = null; clearTimeout(this.timer) },
                        async copy() {
                            try {
                                await navigator.clipboard.writeText(this.key)
                                window.Flux.toast({ variant: 'success', text: @js(__('inventory.licenses.key.copied')) })
                            } catch (error) {
                                window.Flux.toast({ variant: 'danger', text: @js(__('inventory.licenses.key.copy_failed')) })
                            }
                        },
                        init() { this.off = Livewire.hook('commit', ({ component, commit, succeed }) => { if (component.id !== $wire.$id || (commit.calls || []).some((call) => call.method === 'revealKey')) { return } succeed(() => this.hide()) }) },
                        destroy() { if (this.off) { this.off() } clearTimeout(this.timer) },
                    }"
                >
                    <span x-show="key === null" class="flex items-center gap-1">
                        <x-button variant="ghost" size="sm" icon="eye" x-on:click="show()" x-bind:disabled="busy" :aria-label="__('inventory.licenses.key.show_for', ['product' => $license->product])" data-test="show-key">{{ __('inventory.licenses.key.show') }}</x-button>
                    </span>
                    <span x-show="key !== null" x-cloak class="flex flex-wrap items-center gap-1">
                        <code class="select-all break-all rounded bg-surface-muted px-1 text-sm" dir="ltr" x-text="key" data-test="revealed-key"></code>
                        <x-button variant="ghost" size="sm" icon="clipboard" x-on:click="copy()" :aria-label="__('inventory.licenses.key.copy')" data-test="copy-key" />
                        <x-button variant="ghost" size="sm" icon="eye-slash" x-on:click="hide()" :aria-label="__('inventory.licenses.key.hide')" data-test="hide-key" />
                    </span>
                </td>
                <td>
                    <span class="flex items-center justify-end gap-1">
                        <x-button variant="ghost" size="sm" icon="pencil-square" wire:click="openEdit({{ $license->id }})" :aria-label="__('inventory.licenses.edit', ['product' => $license->product])" data-test="edit-license" />
                    </span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <x-ui.pager class="mt-3" :paginator="$licenses" scroll-to="#inventory-licenses-heading" />
@endif
