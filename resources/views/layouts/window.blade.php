<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Enums\Locale::current()->direction() }}">
    <head>
        @include('partials.head')
    </head>
    {{-- One home-screen card in a window of its own (pages::desk.window): no navigation, no top bar; the card fills the window. --}}
    <body class="dk-body min-h-screen" data-request-failed="{{ __('errors.request_failed') }}" data-request-reference="{{ __('errors.reference', ['reference' => ':reference']) }}">
        <div class="dk-scope">
            {{ $slot }}
        </div>
        @fluxScripts
    </body>
</html>
