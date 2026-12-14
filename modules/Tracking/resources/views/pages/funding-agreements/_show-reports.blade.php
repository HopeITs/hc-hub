        {{-- What the donor is owed back: every report, by when, and whether it went out. Collapsed by default. --}}
        <x-card flush as="section" :clip="false" aria-labelledby="reports-heading" data-donor-reports data-tour="agreement-donor-reports" x-data="{ open: false }">
            <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
                <button type="button" class="flex min-h-10 min-w-0 items-center gap-2 text-start" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" aria-controls="donor-reports-body" data-reports-toggle>
                    <flux:icon.chevron-right variant="micro" class="size-4 shrink-0 transition-transform rtl:-scale-x-100 {{ $mutedText }}" x-bind:class="open && 'rotate-90'" />
                    <h2 id="reports-heading" class="text-lg font-bold tracking-tight {{ $inkText }}">{{ __('funding_agreements.donor_reports') }}</h2>
                    <span class="inline-flex min-w-6 items-center justify-center rounded-full bg-secondary-soft px-2 py-0.5 text-xs font-semibold tabular-nums text-secondary-dark dark:bg-surface-2 dark:text-ink">{{ $this->reports->count() }}</span>
                </button>
                <div class="flex flex-wrap items-center gap-2">
                    {{-- No "Compose report" here: the builder makes special reports only (owner, 2026-12-09). --}}
                    @can('funding-agreements.update')
                        <x-button variant="quiet" size="sm" icon="plus" wire:click="openReportCreate" data-test="add-donor-report">{{ __('funding_agreements.add_report') }}</x-button>
                    @endcan
                </div>
            </div>

            <div id="donor-reports-body" x-show="open" x-cloak class="border-t border-panel-border p-2">
            <x-tracking::proposals.partner-note :partner="$proposal->mainPartner" for="reports" class="px-3 pt-2 text-sm" />
            @if ($this->reports->isEmpty())
                <p class="p-3 text-sm {{ $mutedText }}">{{ __('funding_agreements.no_donor_reports_yet') }}</p>
            @else
                <x-tracking::funding.register size="sm" :caption="__('funding_agreements.donor_reports')">
                    <x-slot:head>
                        <x-tracking::funding.register.th>{{ __('funding_agreements.report_title') }}</x-tracking::funding.register.th>
                        <x-tracking::funding.register.th>{{ __('common.type') }}</x-tracking::funding.register.th>
                        <x-tracking::funding.register.th>{{ __('donor_reports.audience') }}</x-tracking::funding.register.th>
                        <x-tracking::funding.register.th>{{ __('donor_reports.period') }}</x-tracking::funding.register.th>
                        <x-tracking::funding.register.th>{{ __('donor_reports.responsible') }}</x-tracking::funding.register.th>
                        <x-tracking::funding.register.th>{{ __('funding_agreements.due') }}</x-tracking::funding.register.th>
                        <x-tracking::funding.register.th>{{ __('funding_agreements.submitted') }}</x-tracking::funding.register.th>
                        <x-tracking::funding.register.th>{{ __('common.state') }}</x-tracking::funding.register.th>
                        <th scope="col"><span class="sr-only">{{ __('common.actions') }}</span></th>
                    </x-slot:head>

                    @foreach ($this->reports as $report)
                        @php
                            $reportDays = (int) \Carbon\CarbonImmutable::today()->diffInDays($report->due_on, false);
                            $reportOverdue = $report->isOverdue();
                            $responsible = $report->responsible_employee_id === null ? null : ($this->reportResponsibles[$report->responsible_employee_id] ?? null);
                        @endphp
                        <tr wire:key="donor-report-{{ $report->id }}" data-donor-report="{{ $report->id }}">
                            <td data-label="{{ __('funding_agreements.report_title') }}" data-wide>
                                <span class="font-semibold" dir="auto">{{ $report->title }}</span>
                                @if ($report->isComposed())
                                    <span class="ms-1 text-xs font-semibold tabular-nums {{ $mutedText }}" data-report-version>{{ __('donor_reports.version_number', ['version' => $report->version]) }}</span>
                                @endif
                            </td>
                            <td data-label="{{ __('common.type') }}">{{ $report->type->label() }}</td>
                            <td data-label="{{ __('donor_reports.audience') }}">{{ $report->audience->label() }}</td>
                            <td class="date" data-label="{{ __('donor_reports.period') }}">
                                @if ($report->isComposed())
                                    <span dir="ltr" class="tabular-nums">{{ $report->period_start->format('Y-m') }} – {{ $report->period_end->format('Y-m') }}</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td data-label="{{ __('donor_reports.responsible') }}">
                                @if ($responsible === null)
                                    <span class="{{ $mutedText }}">{{ __('common.not_assigned') }}</span>
                                @else
                                    <span dir="auto">{{ $responsible['employee']?->name ?? '#'.$report->responsible_employee_id }}</span>
                                    @unless ($responsible['reachable'])
                                        <span class="ms-1 text-xs font-semibold text-status-critical" data-responsible-inactive>{{ __('donor_reports.responsible_unreachable_short') }}</span>
                                    @endunless
                                @endif
                            </td>
                            <td class="date" data-label="{{ __('funding_agreements.due') }}">{{ $report->due_on->translatedFormat(__('formats.date')) }}</td>
                            <td class="date" data-label="{{ __('funding_agreements.submitted') }}">{{ $report->submitted_on?->translatedFormat(__('formats.date')) ?? '—' }}</td>
                            <td data-label="{{ __('common.state') }}" data-report-status>
                                <span @class([
                                    'text-xs font-semibold',
                                    'text-funding' => $report->isSubmitted(),
                                    'text-status-critical' => $reportOverdue,
                                    $mutedText => ! $report->isSubmitted() && ! $reportOverdue,
                                ])>
                                    @if ($report->isSubmitted())
                                        {{ __('funding_agreements.submitted') }}
                                    @elseif ($reportOverdue)
                                        {{ trans_choice('funding_agreements.count_days_overdue', -$reportDays, ['count' => -$reportDays]) }}
                                    @else
                                        {{ trans_choice('funding_agreements.due_in_days', $reportDays, ['count' => $reportDays]) }}
                                    @endif
                                </span>
                            </td>
                            <td>
                                <span class="flex items-center justify-end gap-1">
                                    <x-button variant="ghost" size="icon" icon="eye" :href="route('donor-reports.show', $report)" wire:navigate :aria-label="__('common.view_name', ['name' => $report->title])" data-test="view-report-{{ $report->id }}"  />
                                    @unless ($report->isSubmitted())
                                        @can('submit', $report)
                                            <x-button variant="quiet" size="sm" icon="check" wire:click="openSubmit({{ $report->id }})" data-test="submit-report-{{ $report->id }}">{{ __('funding_agreements.mark_submitted') }}</x-button>
                                        @endcan
                                        {{-- Two icons at most in a row (plan 2.15): edit and delete sit in the row's More menu, delete last. --}}
                                        @php
                                            $canEditReport = auth()->user()->can('funding-agreements.update');
                                            $canDeleteReport = auth()->user()->can('delete', $report);
                                        @endphp
                                        @if ($canEditReport || $canDeleteReport)
                                            <x-ui.action-menu icon-only :label="__('common.more_actions_name', ['name' => $report->title])" data-test="report-menu-{{ $report->id }}">
                                                @if ($canEditReport)
                                                    <flux:menu.item icon="pencil-square" wire:click="openReportEdit({{ $report->id }})" data-test="edit-report-{{ $report->id }}">{{ __('common.edit') }}</flux:menu.item>
                                                @endif
                                                @if ($canDeleteReport)
                                                    <x-slot:danger>
                                                        <flux:menu.item variant="danger" icon="trash" wire:click="confirmReportDelete({{ $report->id }})" data-test="delete-report-{{ $report->id }}">{{ __('funding_agreements.delete_report_name', ['name' => $report->title]) }}</flux:menu.item>
                                                    </x-slot:danger>
                                                @endif
                                            </x-ui.action-menu>
                                        @endif
                                    @endunless
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </x-tracking::funding.register>
            @endif
            </div>
        </x-card>
