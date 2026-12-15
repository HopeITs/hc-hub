<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Enums\Locale::current()->direction() }}" class="ui-hr">
    <head>
        @include('partials.head')
        @include('partials.leave-desk-tab')
    </head>
    {{--
        hc-hr's sign-in page: a column at least as tall as the window, the form centred in what is left and the
        footer after it, so the footer never covers the button on a short window.
    --}}
    <body class="flex min-h-dvh flex-col bg-login-ground antialiased">
        <main class="flex flex-1 items-center justify-center px-4 py-6">
            {{-- The card is 422px wide: this width less the section's 16px sides. --}}
            <div class="w-full max-w-[28.4rem]">
                {{ $slot }}
            </div>
        </main>

        <footer class="flex w-full shrink-0 items-center justify-center border-t border-line-soft p-3 shadow-e1">
            <p class="text-center text-body text-ink-2">{{ __('authentication.copyright_notice', ['year' => now()->year]) }}</p>
        </footer>

        @persist('toast')
            <flux:toast.group position="bottom center">
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
