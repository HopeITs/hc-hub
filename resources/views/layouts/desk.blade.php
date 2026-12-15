{{-- The Tracking Desk frame: the top bar from layouts/app/sidebar, then the page on the Desk ground at the Desk's width, then the closing line the chat bar rests on. --}}
<x-layouts::app.sidebar :title="$title ?? null">
    <div class="dk-scope">
        <main class="dk-wrap" id="main" tabindex="-1" data-desk-page>
            {{ $slot }}
        </main>

        @unless (\App\Support\Desk\DeskTab::current())
            <div class="dk-foot" data-desk-footer aria-hidden="true"></div>
        @endunless
    </div>
</x-layouts::app.sidebar>
