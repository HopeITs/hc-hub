<?php

use App\Support\Home\HomeLayout;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One home-screen card on a page of its own, ported from hc-hr's
 * Dashboard\Window: what a card shows when it is taken out of the browser, as
 * a window of its own or floating on top of every program (home-screen.js
 * popOut). The card is the same component the grid mounts, with the same rule
 * (HomeLayout::allowed here, the component's own checks inside it). A button
 * is a link, not a card, so it has no window. Nothing is written: the window
 * only reads.
 */
new #[Layout('layouts::window'), Title('titles.dashboard')] class extends Component
{
    #[Locked]
    public string $tile = '';

    public function mount(string $tile): void
    {
        $user = auth()->user();
        $tiles = app(HomeLayout::class);

        // Unknown, not allowed or not a card: the same 404, so a key reveals nothing.
        abort_unless($user !== null && ! $tiles->isApp($tile) && $tiles->allowed($user, $tile) && $tiles->component($tile) !== null, 404);

        $this->tile = $tile;
    }

    /**
     * @return array{component: string, params: array<string, mixed>, label: string, look: string}
     */
    public function with(): array
    {
        $tiles = app(HomeLayout::class);
        $label = $tiles->label($this->tile, auth()->user());

        return [
            'component' => (string) $tiles->component($this->tile),
            'params' => ['inTile' => true] + $tiles->componentParams($this->tile),
            'label' => $label,
            // A card with more than one look shows its first one here.
            'look' => HomeLayout::LOOKS[$this->tile][0] ?? '',
        ];
    }
};
?>

{{--
    The card fills the window and is the size container "tile", as in the grid,
    so it lays itself out for the window's size. Every card in the window is
    asked again every minute while the window is in view. Signed out: the card
    is covered by one line that says so, with the way to sign in again.
--}}
<div class="hc-window" data-testid="dashboard-window"
     x-data="{ editing: false, styleOf: () => @js($look), signedOut: false }"
     x-on:hc-window-signed-out.window="signedOut = true">
    <div class="hc-window-card">
        @livewire($component, $params, key('win-'.$tile))
    </div>

    <div class="hc-window-out" x-show="signedOut" x-cloak role="alert">
        <p class="text-body font-bold text-ink">{{ __('home.window.signed_out') }}</p>
        <a href="{{ route('login') }}" target="_blank" rel="noopener"
           class="flex h-8 items-center rounded-control bg-ink px-3 text-small font-semibold text-card">{{ __('home.window.sign_in') }}</a>
    </div>
</div>

@script
<script>
    const MINUTE = 60 * 1000;

    // Every card in the window, read again while the window is in view.
    const timer = setInterval(() => {
        if (document.hidden) return;
        Livewire.all().forEach((component) => {
            if (component.id !== $wire.$id) component.$wire.$refresh();
        });
    }, MINUTE);
    document.addEventListener('livewire:navigating', () => clearInterval(timer), { once: true });

    // The session ended (signed out, or it expired): say so instead of the expired-page dialog.
    Livewire.hook('request', ({ fail }) => {
        fail(({ status, preventDefault }) => {
            if (status === 401 || status === 419) {
                preventDefault();
                clearInterval(timer);
                window.dispatchEvent(new CustomEvent('hc-window-signed-out'));
            }
        });
    });
</script>
@endscript
