@props(['invitation', 'token', 'locale'])

{{--
    What an invitation-only vacancy shows above its form: the one question that
    stands between the visitor and applying, or who they were let in as.
--}}
@php $state = $invitation['state']; @endphp

<section class="mt-4 rounded-[16px] border border-secondary-soft bg-white px-6 py-6 shadow-card sm:px-9" data-invitation-state="{{ $state }}">
    @if ($state === 'ready')
        <p class="text-sm font-semibold uppercase tracking-wide text-primary">{{ __('hr_recruitment.careers.invitation.invited_as') }}</p>
        <p class="mt-1 text-lg font-bold text-secondary-dark" dir="ltr">{{ $invitation['email'] }}</p>
        <p class="mt-4 border-t border-secondary-soft pt-4 text-base leading-7 text-secondary-dark">{{ __('hr_recruitment.careers.invitation.ready_help') }}</p>
    @else
        <h2 class="text-lg font-bold text-secondary-dark">{{ __('hr_recruitment.careers.invitation.title') }}</h2>
        <p class="mt-2 max-w-xl text-base leading-7 text-secondary-medium">{{ __('hr_recruitment.careers.invitation.message') }}</p>

        <form method="POST" action="{{ route('hr.careers.invitation', ['token' => $token]) }}" class="mt-5 flex flex-wrap items-end gap-4" novalidate data-invitation-check>
            @csrf
            <input type="hidden" name="locale" value="{{ $locale }}">
            <div class="min-w-0 flex-1 basis-60">
                <x-ui.form-input
                    id="invitee_email"
                    type="email"
                    :label="__('hr_recruitment.careers.invitation.email')"
                    name="invitee_email"
                    :value="old('invitee_email')"
                    dir="ltr"
                    autocomplete="email"
                    required
                    :aria-invalid="($invitation['error'] ?? null) ? 'true' : null"
                    :aria-describedby="($invitation['error'] ?? null) ? 'invitee_email_error' : null"
                />
            </div>
            <x-ui.button type="submit" tone="primary" size="lg">
                {{ __('hr_recruitment.careers.invitation.check') }}
            </x-ui.button>
        </form>

        @if ($invitation['error'] ?? null)
            <p id="invitee_email_error" class="form-error mt-3" role="alert">
                <flux:icon.exclamation-circle variant="micro" class="size-3.5 shrink-0" />
                {{ $invitation['error'] }}
            </p>
        @endif
    @endif
</section>
