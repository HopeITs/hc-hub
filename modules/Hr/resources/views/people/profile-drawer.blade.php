{{-- The person card (Modules\Hr\Livewire\People\ProfileDrawer). Alpine owns
     opening: a click on any [data-open-profile] (or the window event
     'open-profile') opens the drawer at once and asks the server for that
     person; a spinner shows until the server's copy matches the one asked
     for, so the previous person never stays under a new click. Someone the
     viewer may not see answers with a 404, which closes the drawer with a
     generic message. --}}
<div x-data="{
        show: false,
        requestedId: null,
        get ready() {
            return this.requestedId !== null && this.$wire.employeeId === this.requestedId;
        },
        init() {
            this.$wire.$intercept('openProfile', ({ onError }) => {
                onError(({ response, preventDefault }) => {
                    if (response?.status !== 404) {
                        return;
                    }

                    preventDefault();
                    this.unavailable();
                });
            });

            if (! window.__hcProfileClicks) {
                window.__hcProfileClicks = true;
                document.addEventListener('click', (event) => {
                    const trigger = event.target instanceof Element && event.target.closest('[data-open-profile]');
                    if (! trigger || event.metaKey || event.ctrlKey || event.shiftKey) return;

                    event.preventDefault();
                    window.dispatchEvent(new CustomEvent('open-profile', { detail: { employeeId: Number(trigger.dataset.openProfile) } }));
                }, true);
            }
        },
        open(employeeId) {
            this.requestedId = Number(employeeId);
            this.show = true;

            if (! this.ready) {
                this.$wire.openProfile(this.requestedId);
            }
        },
        unavailable() {
            this.show = false;
            this.requestedId = null;
        },
     }"
     x-cloak
     x-show="show"
     x-on:open-profile.window="open($event.detail.employeeId)"
     x-on:profile-unavailable.window="unavailable()"
     x-on:chat-start.window="show = false"
     x-on:livewire:navigating.window="show = false"
     x-on:keydown.escape.window="show = false"
     class="fixed inset-0 z-50"
     data-test="profile-drawer">

    <div class="absolute inset-0 bg-black/30" x-show="show" x-transition.opacity x-on:click="show = false"></div>

    <div class="absolute inset-x-0 bottom-0 flex max-h-[92dvh] min-h-0 flex-col rounded-t-2xl bg-white shadow-xl dark:bg-surface-1 sm:inset-y-0 sm:end-0 sm:start-auto sm:h-dvh sm:max-h-none sm:w-[28rem] sm:rounded-none"
         role="dialog" aria-modal="true" aria-labelledby="profile-drawer-name"
         x-show="show"
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="translate-y-full sm:translate-y-0 sm:translate-x-full sm:rtl:-translate-x-full"
         x-transition:enter-end="translate-y-0 sm:translate-x-0"
         x-transition:leave="transition ease-in duration-150"
         x-transition:leave-start="translate-y-0 sm:translate-x-0"
         x-transition:leave-end="translate-y-full sm:translate-y-0 sm:translate-x-full sm:rtl:-translate-x-full">

        @if ($employee)
            @php
                $whatsapp = app(\Modules\Hr\Support\Employees\MessageTemplateRenderer::class)->whatsappNumber($employee);
                $contacts = collect([
                    ['icon' => 'phone', 'value' => $employee->work_phone, 'url' => filled($employee->work_phone) ? 'tel:'.$employee->work_phone : null],
                    ['icon' => 'envelope', 'value' => $employee->work_email, 'url' => $employee->mailtoUrl($manager?->work_email)],
                    ['icon' => 'chat-bubble-oval-left', 'value' => $employee->whatsapp_work, 'url' => $whatsapp ? 'https://wa.me/'.$whatsapp : null, 'external' => true],
                ])->filter(fn (array $contact): bool => filled($contact['value']) && filled($contact['url']));
            @endphp
            <div class="flex min-h-0 flex-1 flex-col" x-show="ready">
                <div class="relative shrink-0 px-6 pb-4 pt-6 text-center">
                    <button type="button" x-on:click="show = false" aria-label="{{ __('common.close') }}" class="absolute end-3 top-3 inline-flex size-11 items-center justify-center rounded-full hover:bg-secondary-soft/50">
                        <flux:icon.x-mark class="size-5" />
                    </button>
                    <img src="{{ \Modules\Hr\Models\Employee::avatarUrl((int) $employee->id) }}" alt="" class="mx-auto size-24 rounded-full object-cover">
                    <h2 id="profile-drawer-name" class="mt-3 text-xl font-bold">{{ $employee->name }}</h2>
                    @if ($position)
                        <p class="mt-1 text-secondary-medium dark:text-ink-muted">{{ $position->title }}</p>
                    @endif
                    @if ($employee->is_board_member)
                        <span class="dk-pill dk-mute mt-2">{{ __('hr_people.drawer.board_member') }}</span>
                    @endif
                </div>

                <div class="min-h-0 flex-1 space-y-5 overflow-y-auto overscroll-contain px-4 pb-4 sm:px-6">
                    @if ($position)
                        <dl class="grid grid-cols-2 gap-2">
                            @foreach ([
                                'program' => $position->program?->name,
                                'department' => $position->department?->name,
                                'center' => $position->center?->name,
                                'city' => $position->city?->name ?? $employee->city?->name,
                            ] as $label => $value)
                                <div class="rounded-lg border border-secondary-soft px-3 py-2 dark:border-line">
                                    <dt class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('hr_people.drawer.'.$label) }}</dt>
                                    <dd class="truncate font-semibold">{{ $value ?? '—' }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif

                    <section class="grid gap-2" aria-label="{{ __('hr_people.drawer.contact') }}">
                        <x-hr::chat.message-button :employee-id="$employee->id" :name="$employee->name" variant="row" />
                        @foreach ($contacts as $contact)
                            <a href="{{ $contact['url'] }}" @if (! empty($contact['external'])) target="_blank" rel="noopener" @endif class="flex items-center gap-2 rounded-lg border border-secondary-soft px-3 py-2 font-medium hover:bg-secondary-soft/40 dark:border-line">
                                <flux:icon :name="$contact['icon']" variant="outline" class="size-5 shrink-0" />
                                <span class="truncate" dir="ltr">{{ $contact['value'] }}</span>
                            </a>
                        @endforeach
                    </section>

                    @if ($manager)
                        <section>
                            <h3 class="type-label mb-2 uppercase text-secondary-medium dark:text-ink-muted">{{ __('hr_people.drawer.manager') }}</h3>
                            <button type="button" data-open-profile="{{ $manager->id }}" class="flex w-full items-center gap-3 rounded-lg border border-secondary-soft px-3 py-2 text-start hover:bg-secondary-soft/40 dark:border-line">
                                <img src="{{ \Modules\Hr\Models\Employee::avatarUrl((int) $manager->id) }}" alt="" class="size-9 rounded-full object-cover">
                                <span class="min-w-0">
                                    <span class="block truncate font-semibold">{{ $manager->name }}</span>
                                    <span class="block truncate text-sm text-secondary-medium dark:text-ink-muted">{{ $position->directManager->title }}</span>
                                </span>
                            </button>
                        </section>
                    @endif

                    @if ($reports->isNotEmpty())
                        <section>
                            <h3 class="type-label mb-2 uppercase text-secondary-medium dark:text-ink-muted">{{ __('hr_people.drawer.reports') }}</h3>
                            <div class="grid gap-2">
                                @foreach ($reports as $report)
                                    @forelse ($report['holders'] as $holder)
                                        <button type="button" data-open-profile="{{ $holder->id }}" wire:key="report-{{ $report['position']->id }}-{{ $holder->id }}" class="flex w-full items-center gap-3 rounded-lg border border-secondary-soft px-3 py-2 text-start hover:bg-secondary-soft/40 dark:border-line">
                                            <img src="{{ \Modules\Hr\Models\Employee::avatarUrl((int) $holder->id) }}" alt="" class="size-9 rounded-full object-cover">
                                            <span class="min-w-0">
                                                <span class="block truncate font-semibold">{{ $holder->name }}</span>
                                                <span class="block truncate text-sm text-secondary-medium dark:text-ink-muted">{{ $report['position']->title }}</span>
                                            </span>
                                        </button>
                                    @empty
                                        <div wire:key="report-{{ $report['position']->id }}-vacant" class="flex items-center gap-3 rounded-lg border border-dashed border-secondary-soft px-3 py-2 text-secondary-medium dark:border-line dark:text-ink-muted">
                                            <flux:icon.user class="size-5" />
                                            <span class="min-w-0">
                                                <span class="block truncate font-semibold">{{ __('hr_people.drawer.vacant') }}</span>
                                                <span class="block truncate text-sm">{{ $report['position']->title }}</span>
                                            </span>
                                        </div>
                                    @endforelse
                                @endforeach
                            </div>
                        </section>
                    @endif
                </div>

                @if (filled($employee->username))
                    <div class="shrink-0 border-t border-secondary-soft px-4 py-4 dark:border-line sm:px-6">
                        <a href="{{ route('hr.employees.show', ['employee' => $employee->username]) }}" wire:navigate class="dk-btn dk-primary w-full justify-center" data-test="profile-drawer-full">{{ __('hr_people.drawer.full_profile') }}</a>
                    </div>
                @endif
            </div>
        @endif

        <div class="flex flex-1 items-center justify-center p-8" x-show="! ready">
            <flux:icon.loading class="size-6" />
        </div>
    </div>
</div>
