<?php

use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Leave\ChooseBirthdayHoliday;
use Modules\Hr\Actions\Leave\DecideBirthdayHoliday;
use Modules\Hr\Support\Leave\BirthdayHoliday;

/*
 * The birthday holiday on My leaves (hc-hr's employee.leave.birthday-holiday-card):
 * the volunteer's own birthday day and, for a direct manager, the moved days
 * waiting for them. Renders nothing when there is neither. The same rules
 * and words as the Birthday holiday page (⚡birthday-choices).
 */
new class extends Component {
    /** @var array<string, string> the day picked per "holidayId:year" */
    public array $picked = [];

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @return Collection<int, array<string, mixed>> */
    #[Computed]
    public function own(): Collection
    {
        $birthdays = app(BirthdayHoliday::class);
        $contract = $birthdays->contractOfUser($this->user());

        if ($contract === null) {
            return collect();
        }

        $today = CarbonImmutable::today();

        return collect($birthdays->occurrencesFor($contract, $today->subDays(7), $today->addYear()));
    }

    /** @return Collection<int, \Modules\Hr\Models\BirthdayHolidayChoice> */
    #[Computed]
    public function team(): Collection
    {
        return collect(app(BirthdayHoliday::class)->pendingFor($this->user()));
    }

    public function choose(string $key): void
    {
        if (preg_match('/^(\d+):(\d{4})$/', $key, $match) !== 1) {
            return;
        }

        try {
            app(ChooseBirthdayHoliday::class)->handle($this->user(), (int) $match[1], (int) $match[2], $this->picked[$key] ?? null);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['picked.'.$key => collect($exception->errors())->flatten()->all()]);
        }

        unset($this->own);

        Flux::toast(variant: 'success', text: __('hr_leave.calendar.birthday.requested'));
    }

    public function decide(int $choiceId, bool $approve): void
    {
        app(DecideBirthdayHoliday::class)->handle($this->user(), $choiceId, $approve);

        unset($this->team);

        Flux::toast(variant: 'success', text: __($approve ? 'hr_leave.calendar.birthday.approved_toast' : 'hr_leave.calendar.birthday.rejected_toast'));
    }
};
?>

@php
    use Modules\Hr\Models\BirthdayHolidayChoice;

    $format = fn ($date) => \Carbon\CarbonImmutable::parse($date)->translatedFormat('l j F');
    $own = $this->own;
    $team = $this->team;
@endphp

<div>
    @if ($own->isNotEmpty() || $team->isNotEmpty())
        <div class="mb-6 space-y-4 rounded-surface border border-line-soft bg-card p-4 shadow-e1" data-birthday-card>
            @if ($own->isNotEmpty())
                <section>
                    <h2 class="mb-2 font-semibold">{{ __('hr_leave.calendar.birthday.card_title') }}</h2>

                    @foreach ($own as $occurrence)
                        @php
                            $key = $occurrence['holiday']->id.':'.$occurrence['year'];
                            $choice = $occurrence['choice'];
                        @endphp
                        <div class="mb-3 last:mb-0" wire:key="bday-{{ $key }}">
                            @if (! $occurrence['conflict'])
                                <p>{{ __('hr_leave.calendar.birthday.on_day', ['date' => $format($occurrence['date'])]) }}</p>
                            @elseif ($choice?->status === BirthdayHolidayChoice::APPROVED)
                                <p>{{ __('hr_leave.calendar.birthday.approved', ['date' => $format($choice->chosen_date)]) }}</p>
                            @else
                                <p class="mb-2">
                                    @if ($choice?->status === BirthdayHolidayChoice::PENDING)
                                        {{ __('hr_leave.calendar.birthday.pending', ['date' => $format($choice->chosen_date)]) }}
                                    @elseif ($choice?->status === BirthdayHolidayChoice::REJECTED)
                                        {{ __('hr_leave.calendar.birthday.rejected', ['date' => $format($choice->chosen_date)]) }}
                                    @else
                                        {{ __('hr_leave.calendar.birthday.needs_choice', ['date' => $format($occurrence['date'])]) }}
                                    @endif
                                </p>

                                @php
                                    $weekStart = $occurrence['date']->startOfWeek(\Carbon\CarbonInterface::MONDAY)->toDateString();
                                    $weekEnd = $occurrence['date']->endOfWeek(\Carbon\CarbonInterface::SUNDAY)->toDateString();
                                @endphp
                                <div class="flex flex-wrap items-end gap-2">
                                    <x-ui.form-input wire:model="picked.{{ $key }}" type="date" :label="__('hr_leave.calendar.birthday.chosen_date')" :min="$weekStart" :max="$weekEnd" class="min-w-44" />
                                    <x-button type="button" variant="primary" wire:click="choose('{{ $key }}')" data-test="choose-birthday">{{ __('hr_leave.calendar.birthday.choose') }}</x-button>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endif

            @if ($team->isNotEmpty())
                <section>
                    <h2 class="mb-2 font-semibold">{{ __('hr_leave.calendar.birthday.team_title') }}</h2>
                    <ul class="space-y-2">
                        @foreach ($team as $choice)
                            <li class="flex flex-wrap items-center justify-between gap-2" wire:key="bday-team-{{ $choice->id }}">
                                <span>{{ __('hr_leave.calendar.birthday.team_row', ['name' => $choice->employee?->name, 'date' => $format($choice->chosen_date)]) }}</span>
                                <span class="flex gap-2">
                                    <x-button type="button" variant="primary" wire:click="decide({{ $choice->id }}, true)">{{ __('hr_leave.calendar.birthday.approve') }}</x-button>
                                    <x-button type="button" variant="outline" wire:click="decide({{ $choice->id }}, false)">{{ __('hr_leave.calendar.birthday.reject') }}</x-button>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    @endif
</div>
