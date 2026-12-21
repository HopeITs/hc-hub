<?php

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;

test('table rows dim while the page waits on the server', function () {
    $table = Blade::render('<x-ui.data-table><x-slot:head><th>Name</th></x-slot:head><tr><td>Row</td></tr></x-ui.data-table>');

    expect($table)->toContain('wire:loading.class.delay="opacity-60"')->toContain('motion-reduce:transition-none');
});

test('a linked stat tile lifts on hover only for people who accept motion', function () {
    $tile = Blade::render('<x-ui.stat-tile label="Open" value="3" href="/tasks" icon="inbox" />');

    expect($tile)->toContain('hover:-translate-y-0.5')->toContain('motion-reduce:hover:translate-y-0')
        ->toContain('motion-reduce:group-hover:scale-100')->not->toContain('transition-all');
});

test('the button press is switched off for reduced motion', function () {
    $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path('css/base.css')));

    preg_match('/@media \(prefers-reduced-motion: reduce\) \{\s*\[data-flux-button\]:active \{([^}]*)\}/', $css, $reduced);

    expect($reduced[1])->toContain('scale: none;');
});

test('every motion runs on one clock: none over 200ms, leaving quicker than arriving', function () {
    preg_match_all('/--motion-(\w+): (\d+)ms;/', file_get_contents(resource_path('css/motion.css')), $found);
    $clock = array_combine($found[1], array_map(intval(...), $found[2]));
    $script = file_get_contents(resource_path('js/motion.js'));

    expect($clock)->toHaveKeys(['fast', 'base', 'panel', 'exit'])
        ->and(max($clock))->toBeLessThanOrEqual(200)
        ->and($clock['exit'])->toBeLessThan($clock['panel'])
        // The script takes its times from the tokens and has none of its own.
        ->and($script)->not->toMatch('/duration: \d/')
        ->toContain('getPropertyValue(token)')
        ->toContain('if (!element || reduced())');
});

test('going from page to page fades in the content alone, never the sidebar or top bar', function () {
    $script = file_get_contents(resource_path('js/motion.js'));

    expect($script)->toContain("document.addEventListener('livewire:navigating'")
        ->toContain("onSwap?.(() => fadeIn(document.querySelector('[data-page-scroll]')))");
});

test('a relation tab\'s look follows aria-selected, so a click shows at once', function () {
    $tabs = Blade::render('<x-ui.relation-tabs :tabs="$tabs" active="a" />', ['tabs' => [['key' => 'a', 'label' => 'A'], ['key' => 'b', 'label' => 'B']]]);

    expect(substr_count($tabs, 'aria-selected:border-primary'))->toBe(2)
        ->and(substr_count($tabs, 'aria-selected="true"'))->toBe(1);
});

test('a progress bar slides its fill to the new value from the start edge in both directions', function () {
    $bar = Blade::render('<x-ui.progress-bar :value="40" />');

    expect($bar)->toContain('style="--fill: 40"')
        ->toContain('translate-x-[calc((var(--fill)_-_100)_*_1%)]')
        ->toContain('rtl:translate-x-[calc((100_-_var(--fill))_*_1%)]')
        ->toContain('motion-reduce:transition-none')
        ->and(Blade::render('<x-ui.progress-bar :value="140" />'))->toContain('style="--fill: 100"');
});

test('the sidebar and file field motion stays still for reduced motion', function () {
    $strip = fn (string $file): string => preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path($file)));
    $shell = $strip('css/desk-shell.css');
    $forms = $strip('css/forms.css');

    expect($shell)->toContain('.dk-side-gchev { transition: none; }')
        ->toContain('.dk-side-g > ul { transition: none !important; }')
        ->toContain('.dk-side-fly-from { transform: none; }')
        ->and($forms)->toMatch('/prefers-reduced-motion: reduce\) \{\s*\.form-file-from \{\s*transform: none;/');
});

test('the sidebar eases open and closed only while its toggle moves it, and not for reduced motion', function () {
    $shell = preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path('css/desk-shell.css')));
    $script = file_get_contents(resource_path('js/side-nav.js'));

    // hc-hr's clock: --sidebar-duration and --ease-sidebar (resources/css/sidebar.css).
    expect($shell)->toContain('html.dk-nav-moving .dk-app { transition: grid-template-columns var(--sidebar-duration) var(--ease-sidebar); }')
        ->toContain('html.dk-nav-open.dk-nav-closing { --side-w: var(--side-rail); }')
        ->not->toMatch('/^\s*\.dk-app \{[^}]*transition/m')
        ->toMatch('/prefers-reduced-motion: reduce\) \{[^@]*html\.dk-nav-moving \.dk-app \{ transition: none; \}/')
        ->and($script)->toContain("window.matchMedia('(prefers-reduced-motion: reduce)').matches")
        ->toContain("root.remove('dk-nav-closing', 'dk-nav-moving', 'dk-nav-swap');");
});

test('the sidebar slides soft and quick, and the home grid lays out once when it stops', function () {
    $css = file_get_contents(resource_path('css/sidebar.css'));
    $side = file_get_contents(resource_path('js/side-nav.js'));
    $home = file_get_contents(resource_path('js/home/home-screen.js'));

    // An ease-out curve that answers at once, on a short clock; the JS timer outlasts it a little.
    expect($css)->toContain('--ease-sidebar: cubic-bezier(0.32, 0.72, 0, 1);')
        ->toContain('--sidebar-duration: 420ms;')
        ->not->toContain('cubic-bezier(0.45, 0, 0.15, 1)')
        ->and($side)->toContain('const SlideMs = 440;')
        ->toContain("window.dispatchEvent(new Event('hc-nav-settled'));")
        // Mid-slide the grid neither re-counts its columns nor resizes its charts.
        ->and($home)->toContain("const sliding = () => document.documentElement.classList.contains('dk-nav-moving');")
        ->toContain("window.addEventListener('hc-nav-settled', onSettled);")
        ->toContain("if (document.documentElement.classList.contains('dk-nav-moving')) return;");
});

test('the sidebar\'s inside fades out, changes shape unseen and fades back in while the column slides', function () {
    $css = file_get_contents(resource_path('css/sidebar.css'));
    $side = file_get_contents(resource_path('js/side-nav.js'));

    expect($css)->toMatch('/@keyframes hc-nav-swap \\{\\s*0% \\{ opacity: 1; \\}\\s*30%, 42% \\{ opacity: 0; \\}\\s*100% \\{ opacity: 1; \\}/')
        ->toContain('html.dk-nav-swap .dk-side > :not([data-side-toggle]) {')
        ->toContain('html.dk-nav-swap .dk-side :not(.nav-arrow) {')
        // The rail/full switch happens inside the faded window (30%-42% of 420ms).
        ->and($side)->toContain('const SwapMs = 150;')
        ->toContain("this.swapTimer = setTimeout(() => root.toggle('sidebar-rail', ! this.expanded), SwapMs);")
        ->toContain("root.add('dk-nav-moving', 'dk-nav-swap');");
});

test('every control in the top bar is exactly as tall as the search box', function () {
    $css = file_get_contents(resource_path('css/desk-shell.css'));

    // The search pill is 35px; the tools pill (3 + 29 + 3), the other language and the avatar match it.
    expect($css)->toContain('.dk-top-find .dk-ask { position: relative; width: 100%; height: 35px;')
        ->toContain('.dk-tools { height: auto; padding: 3px; gap: 2px; border: 0; border-radius: var(--radius-round);')
        ->toContain('height: 29px !important; padding: 0; border-radius: var(--radius-round) !important;')
        ->toContain('width: 29px !important; min-width: 29px !important; height: 29px !important;')
        ->toContain('.dk-top .dk-top-lang .dk-iconbtn { min-width: 35px; height: 35px;')
        ->toContain('.dk-top .dk-me .dk-avatar { display: block; width: 35px; height: 35px;');
});

test('a wire:navigate visit keeps the sidebar open or on the rail, as it was', function () {
    $script = file_get_contents(resource_path('js/side-nav.js'));

    // Livewire copies the new page's <html> class over the old; the state is put back on swap, before Alpine reads it.
    expect($script)->toContain("const NAV_STATE = ['dk-nav-open', 'sidebar-rail'];")
        ->toMatch("/addEventListener\\('livewire:navigating', \\(event\\) => \\{[^@]*?event\\.detail\\?\\.onSwap\\?\\.\\(\\(\\) => \\{[^@]*?NAV_STATE\\.forEach\\(\\(name\\) => after\\.toggle\\(name, kept\\.includes\\(name\\)\\)\\);/");
});

test('the rail\'s circles sit outside any layer so they beat each link\'s own utilities, as in hc-hr', function () {
    $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path('css/sidebar.css')));
    $layered = substr($css, 0, strpos($css, '@media (min-width: 900px)'));

    expect(substr_count($layered, '{') - substr_count($layered, '}'))->toBe(0)
        ->and($css)->toMatch('/\.sidebar-rail \.nav-link \{\s*width: 2\.75rem;\s*min-height: 2\.75rem;/');
});

test('page content starts 115px from the top, as hc-hr\'s main, below the rail\'s first icon line', function () {
    expect(file_get_contents(resource_path('css/desk-shell.css')))
        ->toContain('.dk-scope main { padding-top: calc(115px - var(--top-h)); }');
});

test('the sidebar shows page names by default and stays a rail only for people who chose it', function () {
    $head = file_get_contents(resource_path('views/partials/head.blade.php'));

    // Width and look are told together, before the first paint: a rail never shows its labels on a refresh.
    expect($head)->toContain("classList.add(localStorage.getItem('hc-nav') !== 'rail' ? 'dk-nav-open' : 'sidebar-rail')")
        ->not->toContain("localStorage.getItem('hc-nav') === 'open'");
});

test('the dashboard cards come in on the hub clock, without sliding across the page', function () {
    $script = file_get_contents(resource_path('js/home/home-screen.js'));
    $enter = Str::between($script, 'enter(tiles) {', 'waiting() {');

    expect($enter)->toContain('duration: panelMs()')->toContain('translate3d(0, 8px, 0)')->toContain('reducedMotion()')
        ->and($script)->toContain("window.hcMotion.time('--motion-panel')");
});

test('the dashboard leaves no empty band between the groups and the first card', function () {
    $screen = file_get_contents(resource_path('js/home/home-screen.js'));
    $css = file_get_contents(resource_path('css/home.css'));

    // A card dropped lower down closes up at rest; while customising the real cells show.
    expect($screen)->toContain('this.editing ? placed : liftTop(placed)')
        ->and($css)->toMatch('/\.hc-dock \{[^}]*margin-bottom: 8px;\s*padding-top: 8px;/');
});

test('sending a dashboard card to the strip moves no other card', function () {
    $screen = file_get_contents(resource_path('js/home/home-screen.js'));
    $css = file_get_contents(resource_path('css/home.css'));

    // The strip keeps one tab's height whether it is empty or not.
    expect($css)->toMatch('/\.hc-dock-list \{[^}]*min-height: 36px;/')
        ->not->toContain('.hc-dock-empty > .hc-dock-list')
        // The places are noted before the card goes, from its button and from its corner.
        ->and(Str::between($screen, 'minimise(key) {', 'this.flip('))->toContain('this.hold();')
        ->and(Str::between($screen, 'const up = () => {', 'if (changed)'))->toContain('this.hold();')->toContain('this.flip(');
});

test('a sidebar group\'s arrow stays put when the group opens: a long link never widens the fold', function () {
    $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path('css/sidebar.css')));

    expect($css)->toMatch('/\.nav-fold \{[^}]*grid-template-columns: minmax\(0, 1fr\);/');
});
