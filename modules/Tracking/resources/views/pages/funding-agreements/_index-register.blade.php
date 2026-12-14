{{--
    The Table view of the funding agreements page: the sortable register of agreements and its pager. Included by
    ⚡index.blade.php, which supplies $chosen, $selectedYear, $yearOnly,
    $sortKey and $sortDirection.
--}}
@use('Modules\Tracking\Models\DonorProposal')
@use('Modules\Tracking\Support\AgreementHealth')
@use('Modules\Tracking\Support\AgreementMoney')
        @php
            $columns = AgreementMoney::registerColumns(year: $selectedYear, yearOnly: $yearOnly);
        @endphp

        <x-tracking::funding.totals :lines="$totalLines" />

        {{-- 2xl (104rem) was the min-width fourteen money columns needed. Six fit in
             sm (56rem), so the table stops forcing a sideways scroll and its heading
             row sticks again; the agreement name takes whatever slack is left. --}}
        <x-tracking::funding.register size="sm" :caption="__('finance_tables.agreements_caption')">
            <x-slot:head>
                <x-tracking::funding.register.th sort="agreement" :active="$sortKey" :dir="$sortDirection">{{ __('finance_tables.agreement') }}</x-tracking::funding.register.th>
                <x-tracking::funding.register.th>{{ __('common.status') }}</x-tracking::funding.register.th>
                <x-tracking::funding.agreement-head :columns="$columns" sortable :active="$sortKey" :dir="$sortDirection" />
            </x-slot:head>

            @foreach ($this->rows as $agreement)
                @php
                    $agreementName = $agreement->donor->name.' · '.$agreement->proposal->name;
                @endphp
                <x-tracking::funding.agreement-row :agreement="$agreement" :columns="$columns" :year-only="$yearOnly">
                    <x-slot:lead>
                        <td data-label="{{ __('finance_tables.agreement') }}" data-wide>
                            @can('donors.view')
                                <a href="{{ route('donors.show', $agreement->donor) }}" wire:navigate class="font-semibold underline-offset-2 hover:underline">{{ $agreement->donor->name }}</a>
                            @else
                                <span class="font-semibold">{{ $agreement->donor->name }}</span>
                            @endcan
                            @if ($agreement->proposal->mainPartner !== null)
                                <span class="block text-xs text-secondary-medium dark:text-ink-muted" dir="auto" data-main-partner-line>{{ __('proposals.via_main_partner', ['name' => $agreement->proposal->mainPartner->name]) }}</span>
                            @endif
                            <span class="sub">
                                @can('proposals.view')
                                    <a href="{{ route('proposals.show', $agreement->proposal) }}" wire:navigate class="underline-offset-2 hover:underline">{{ $agreement->proposal->name }}</a>
                                @else
                                    {{ $agreement->proposal->name }}
                                @endcan
                                · {{ $agreement->proposal->status->label() }}
                            </span>
                            {{-- An agreement with no external number says nothing about it: a whole
                             line of "no external project number" on most rows is not information. --}}
                        @if (filled($agreement->external_project_number))
                            <span class="sub">{{ $agreement->external_project_number }}</span>
                        @endif
                        </td>

                        @php
                            $health = AgreementHealth::of($agreement);
                        @endphp
                        <td data-label="{{ __('common.status') }}" data-cell="health" data-health="{{ $health }}">
                            {{-- Phase 6: hc-hr's status chip, told by its shape and words. --}}
                            <x-status :tone="[AgreementHealth::ATTENTION => 'attn', AgreementHealth::MOVING => 'work', AgreementHealth::NOT_STARTED => 'wait'][$health]" :label="AgreementHealth::label($health)" />
                        </td>
                    </x-slot:lead>

                    <x-slot:actions>
                        {{-- No delete here: an agreement is deleted from its edit form, and only while nothing is filed under it. --}}
                        <td>
                            <span class="flex items-center justify-end">
                                <x-button variant="ghost" size="icon" icon="eye" :href="route('funding-agreements.show', $agreement)" wire:navigate :aria-label="__('common.view_name', ['name' => $agreementName])"  />
                                @can('funding-agreements.update')
                                    <x-button variant="ghost" size="icon" icon="pencil-square" wire:click="openEditModal({{ $agreement->id }})" :aria-label="__('common.edit_name', ['name' => $agreementName])" data-test="edit-agreement-{{ $agreement->id }}"  />
                                @endcan
                            </span>
                        </td>
                    </x-slot:actions>
                </x-tracking::funding.agreement-row>
            @endforeach
        </x-tracking::funding.register>

        <x-ui.pager show-sizes :paginator="$this->rows" :per-page="(string) $this->registerPerPage()" :sizes="$this->registerPageSizes()" scroll-to="#agreement-directory-heading" />
