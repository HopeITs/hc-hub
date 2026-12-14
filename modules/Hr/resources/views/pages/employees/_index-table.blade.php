{{--
    The employee directory's table. Included by ⚡index.blade.php; reads
    $employees (the paginator), $hasFilters and the page's presence dots.
--}}
@use('Modules\Core\Models\City')
@use('Modules\Hr\Enums\EmployeeStatus')
@use('Modules\Hr\Models\Employee')

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $canUpdate = auth()->user()->can('employees.update');
    $canDelete = auth()->user()->can('employees.delete');
    $presence = $this->presence;
@endphp

@if ($employees->isEmpty())
    <x-center-empty-state icon="users" :title="__('hr_employees.empty.heading')" :description="$hasFilters ? __('common.change_the_search_or_filters_and_try_again') : __('hr_employees.empty.body')">
        @if ($hasFilters)
            <x-slot:action>
                <x-button variant="primary" icon="arrow-path" wire:click="clearFilters">{{ __('common.reset_filters') }}</x-button>
            </x-slot:action>
        @endif
    </x-center-empty-state>
@else
    <x-ui.data-table loading-target="search,view,city,program,department,gotoPage,nextPage,previousPage,clearFilters" :caption="__('hr_employees.titles.index')">
        <x-slot:head>
            <th>{{ __('common.name') }}</th>
            <th>{{ __('hr_employees.fields.position') }}</th>
            <th>{{ __('hr_employees.fields.work_email') }}</th>
            <th class="w-36">{{ __('common.city') }}</th>
            <th class="w-40">{{ __('common.status') }}</th>
            <th class="w-36"><span class="sr-only">{{ __('common.actions') }}</span></th>
        </x-slot:head>

        @foreach ($employees as $employee)
            @php
                $status = EmployeeStatus::for($employee);
                $position = $employee->contracts->sortByDesc('start_date')->first()?->position;
                $reviewAfter = match ($status) {
                    EmployeeStatus::Incomplete => Employee::DRAFT_REVIEW_DAYS,
                    EmployeeStatus::AwaitingContract => Employee::AWAITING_REVIEW_DAYS,
                    default => null,
                };
                $needsReview = $reviewAfter !== null && ($employee->updated_at?->lt(now()->subDays($reviewAfter)) ?? false);
            @endphp
            <tr wire:key="employee-{{ $employee->id }}" data-employee="{{ $employee->id }}">
                <td>
                    <span class="flex min-w-0 items-center gap-2.5">
                        <span class="relative shrink-0">
                            <x-ui.avatar :src="Employee::photoUrl($employee->id)" class="size-9 rounded-full" :size="36" />
                            <x-hr::employees.presence :status="$presence[$employee->id] ?? null" on-avatar />
                        </span>
                        <span class="min-w-0">
                            <a href="{{ filled($employee->username) ? route('hr.employees.show', $employee->username) : '#' }}" class="block max-w-full truncate text-start font-semibold hover:underline" dir="auto" data-open-profile="{{ $employee->id }}">{{ $employee->name }}</a>
                            <span class="block truncate text-xs {{ $muted }}" dir="auto">{{ $employee->secondary_name }}</span>
                        </span>
                    </span>
                </td>
                <td>
                    @if ($position !== null)
                        <span class="block" dir="auto">{{ $position->title }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>
                    @if ($employee->account?->email)
                        <span dir="ltr" class="break-all">{{ $employee->account->email }}</span>
                    @else
                        <span class="{{ $muted }}">—</span>
                    @endif
                </td>
                <td>{{ City::nameOf($employee->city_id) ?: '—' }}</td>
                <td>
                    <x-hr::employees.status-badge :status="$status" />
                    @if ($needsReview)
                        <x-status tone="warn" icon="clock" class="ms-1" data-test="needs-review">{{ __('hr_employees.needs_review') }}</x-status>
                    @endif
                </td>
                <td>
                    {{-- Row actions: at most 2 visible icons (view, edit) + the More menu; delete always last inside it. --}}
                    @php
                        $canToggle = $canUpdate && ! ($employee->isDraft() || $employee->isAwaitingContract());
                        $canArchive = $canDelete && ! ($employee->isDraft() || $employee->isArchived());
                        $hasMenu = $canToggle || $canArchive || $canDelete;
                    @endphp
                    <span class="flex items-center justify-end gap-1">
                        @if ($employee->username)
                            <x-button variant="ghost" size="sm" icon="eye" :href="route('hr.employees.show', $employee->username)" wire:navigate :aria-label="__('common.view_name', ['name' => $employee->name])"  />
                        @endif
                        @if ($canUpdate)
                            <x-button variant="ghost" size="sm" icon="pencil-square" :href="route('hr.employees.edit', $employee->id)" wire:navigate :aria-label="__('common.edit_name', ['name' => $employee->name])"  />
                        @endif
                        @if ($hasMenu)
                            <x-ui.action-menu icon-only :label="__('common.more_actions_name', ['name' => $employee->name])">
                                @if ($canToggle)
                                    <flux:menu.item :icon="$employee->is_active ? 'pause' : 'play'" wire:click="confirm('toggle', {{ $employee->id }})">{{ $employee->is_active ? __('hr_employees.actions.deactivate_name', ['name' => $employee->name]) : __('hr_employees.actions.activate_name', ['name' => $employee->name]) }}</flux:menu.item>
                                @endif
                                @if ($canArchive)
                                    <flux:menu.item icon="archive-box" wire:click="confirm('archive', {{ $employee->id }})" data-test="archive-employee-{{ $employee->id }}">{{ __('hr_employees.actions.archive_name', ['name' => $employee->name]) }}</flux:menu.item>
                                @endif
                                @if ($canDelete)
                                    <x-slot:danger>
                                        <flux:menu.item icon="trash" variant="danger" wire:click="confirm('delete', {{ $employee->id }})">{{ __('common.delete_name', ['name' => $employee->name]) }}</flux:menu.item>
                                    </x-slot:danger>
                                @endif
                            </x-ui.action-menu>
                        @endif
                    </span>
                </td>
            </tr>
        @endforeach
    </x-ui.data-table>

    <x-ui.pager class="mt-3" :paginator="$employees" scroll-to="#hr-employees-heading" />
@endif
