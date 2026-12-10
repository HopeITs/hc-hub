        {{-- What the donor is owed back: every report, by when, and whether it went out. --}}
        <section class="min-w-0" aria-labelledby="reports-heading" data-donor-reports data-tour="agreement-donor-reports">
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-2">
                <h2 id="reports-heading" class="text-xl font-bold tracking-tight {{ $inkText }}">
                    {{ __('funding_agreements.donor_reports') }}
                    <span class="ms-1 text-base font-semibold tabular-nums {{ $mutedText }}">{{ $this->reports->count() }}</span>
                </h2>
                <x-tracking::proposals.partner-note :partner="$proposal->mainPartner" for="reports" class="w-full text-sm" />
                <div class="flex flex-wrap items-center gap-2">
                    @can('reports.aggregate')
                        <x-button variant="quiet" size="sm" icon="document-chart-bar" :href="route('donor-reports.compose', ['proposal' => $agreement->proposal_id])" wire:navigate data-test="compose-donor-report">{{ __('donor_reports.compose_report') }}</x-button>
                    @endcan
                    @can('funding-agreements.update')
                        <x-button variant="quiet" size="sm" icon="plus" wire:click="openReportCreate" data-test="add-donor-report">{{ __('funding_agreements.add_report') }}</x-button>
                    @endcan
                </div>
            </div>

            @if ($this->reports->isEmpty())
                <p class="mt-4 text-sm {{ $mutedText }}">{{ __('funding_agreements.no_donor_reports_yet') }}</p>
            @else
                <x-tracking::funding.register class="mt-4" size="sm" :caption="__('funding_agreements.donor_reports')">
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
        </section>
