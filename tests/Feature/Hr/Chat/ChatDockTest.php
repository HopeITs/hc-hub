<?php

namespace Tests\Feature\Hr\Chat;

use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Modules\Hr\Events\ChatConversationUpdated;
use Modules\Hr\Livewire\Chat\Dock;
use Modules\Hr\Livewire\Chat\HeaderButton;
use Modules\Hr\Livewire\Chat\Window;
use Modules\Hr\Models\ChatMessage;
use RuntimeException;
use Spatie\Permission\Models\Role;

class ChatDockTest extends ChatTestCase
{
    public function test_nothing_of_the_chat_shows_while_it_is_switched_off(): void
    {
        config(['chat.enabled' => false]);

        $this->actingAs($this->person())
            ->get(route('dashboard'))
            ->assertDontSee('data-testid="chat-dock"', false)
            ->assertDontSee('data-testid="chat-header-button"', false);
    }

    public function test_the_dock_and_header_icon_show_when_switched_on(): void
    {
        config(['chat.enabled' => true]);

        $this->actingAs($this->person())
            ->get(route('dashboard'))
            ->assertSee('data-testid="chat-dock"', false)
            ->assertSee('data-testid="chat-header-button"', false);
    }

    public function test_a_blurred_veil_under_the_chats_keeps_cards_from_clashing_with_them(): void
    {
        config(['chat.enabled' => true]);

        $this->actingAs($this->person())
            ->get(route('dashboard'))
            ->assertSee('class="hc-chat-veil" aria-hidden="true"', false);

        $css = file_get_contents(resource_path('css/desk-shell.css'));
        preg_match('/\.hc-chat-veil \{(.*?)\n    \}/s', $css, $veil);

        expect($veil[1] ?? '')->toContain('pointer-events: none')
            ->toContain('backdrop-filter: blur(')
            ->toContain('linear-gradient(to top, color-mix(in srgb, var(--ground)')
            ->toContain('mask-image: linear-gradient(to top')
            ->toContain('inset-inline: var(--content-start) calc(var(--content-start) - var(--side-w));')
            ->toContain('height: 9rem')
            ->toContain('bottom: var(--chat-dock-lift, 0px)')
            ->not->toContain('primary');
    }

    public function test_the_dock_starts_on_the_page_contents_start_line(): void
    {
        config(['chat.enabled' => true]);

        $this->actingAs($this->person())
            ->get(route('dashboard'))
            ->assertSee('items-end gap-2 transition-[inset-inline-start] duration-(--sidebar-duration) ease-(--ease-sidebar) md:start-[var(--content-start)]', false);

        expect(file_get_contents(resource_path('css/desk-shell.css')))
            ->toContain('--content-start: calc(var(--side-w) + max(var(--page-gutter), calc((100vw - var(--side-w) - var(--page-w)) / 2)));');
    }

    public function test_the_dock_follows_the_footer_line_inside_the_hubs_scrolling_box(): void
    {
        expect(file_get_contents(resource_path('js/chat.js')))
            ->toContain("document.addEventListener('scroll', updateLift, { passive: true, capture: true });")
            ->toContain('this.sizeWatch = new ResizeObserver(updateLift);')
            ->toContain("document.addEventListener('livewire:navigated', this.watchPage);");
    }

    public function test_an_open_chat_in_the_dock_is_a_panel_its_buttons_send_away_and_the_full_page_is_not(): void
    {
        [$chat, $me] = $this->privateChat();

        $dock = Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])->html();
        $page = Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true, 'mode' => 'page'])->html();

        expect(substr_count($dock, 'data-motion-panel'))->toBe(1)
            ->and(substr_count($dock, 'data-motion-close'))->toBe(2)
            ->and($page)->not->toContain('data-motion-panel');
    }

    public function test_the_list_shows_only_the_viewers_own_chats(): void
    {
        [$mine, $me, $colleague] = $this->privateChat();
        [$theirs, $x, $y] = $this->privateChat();
        $this->chat()->send($colleague, $mine, 'hello there');
        $this->chat()->send($x, $theirs, 'secret plans');

        Livewire::actingAs($me)->test(Dock::class)
            ->call('toggleLauncher')
            ->assertSee($colleague->employee->name)
            ->assertSee('hello there')
            ->assertDontSee($y->employee->name)
            ->assertDontSee('secret plans');
    }

    public function test_tabs_handed_back_by_the_browser_are_checked_again(): void
    {
        [$mine, $me] = $this->privateChat();
        [$foreign] = $this->privateChat();

        Livewire::actingAs($me)->test(Dock::class)
            ->call('restore', [['id' => $foreign->id, 'open' => true], ['id' => $mine->id, 'open' => false], ['id' => 999999]])
            ->assertSet('tabs', [['id' => $mine->id, 'open' => false]])
            ->call('openConversation', $foreign->id)
            ->assertSet('tabs', [['id' => $mine->id, 'open' => false]]);
    }

    public function test_a_full_load_brings_the_tabs_back_minimised(): void
    {
        [$first, $me] = $this->privateChat();
        $second = $this->chat()->openPrivate($me, $this->person());

        Livewire::actingAs($me)->test(Dock::class)
            ->call('restore', [['id' => $first->id, 'open' => true], ['id' => $second->id, 'open' => true]])
            ->assertSet('tabs', [['id' => $first->id, 'open' => false], ['id' => $second->id, 'open' => false]]);
    }

    public function test_another_page_minimises_every_open_tab_but_the_one_kept_open(): void
    {
        [$first, $me] = $this->privateChat();
        $second = $this->chat()->openPrivate($me, $this->person());

        Livewire::actingAs($me)->test(Dock::class)
            ->call('openConversation', $first->id)
            ->call('openConversation', $second->id)
            ->call('minimizeAll')
            ->assertSet('tabs', [['id' => $second->id, 'open' => false], ['id' => $first->id, 'open' => false]])
            ->assertDispatched('chat-tabs-changed')
            ->call('openConversation', $first->id)
            ->call('openConversation', $second->id)
            ->call('minimizeAll', $first->id)
            ->assertSet('tabs', [['id' => $second->id, 'open' => false], ['id' => $first->id, 'open' => true]]);
    }

    public function test_the_chats_list_parks_the_first_chat_and_opens_it_again_when_it_closes(): void
    {
        [$first, $me] = $this->privateChat();
        $second = $this->chat()->openPrivate($me, $this->person());

        Livewire::actingAs($me)->test(Dock::class)
            ->call('openConversation', $second->id)
            ->call('minimize', $second->id)
            ->call('openConversation', $first->id)
            ->call('toggleLauncher')
            ->assertSet('tabs', [['id' => $first->id, 'open' => false], ['id' => $second->id, 'open' => false]])
            ->call('toggleLauncher')
            ->assertSet('tabs', [['id' => $first->id, 'open' => true], ['id' => $second->id, 'open' => false]])
            ->assertSet('parkedForLauncher', null);
    }

    public function test_a_minimised_first_chat_stays_minimised_after_the_list(): void
    {
        [$first, $me] = $this->privateChat();

        Livewire::actingAs($me)->test(Dock::class)
            ->call('openConversation', $first->id)
            ->call('minimize', $first->id)
            ->call('toggleLauncher')
            ->call('toggleLauncher')
            ->assertSet('tabs', [['id' => $first->id, 'open' => false]]);
    }

    public function test_picking_a_chat_from_the_list_opens_it_and_the_parked_one_beside_it(): void
    {
        [$first, $me] = $this->privateChat();
        $second = $this->chat()->openPrivate($me, $this->person());

        Livewire::actingAs($me)->test(Dock::class)
            ->call('openConversation', $first->id)
            ->call('toggleLauncher')
            ->call('openConversation', $second->id)
            ->assertSet('launcherOpen', false)
            ->assertSet('tabs', [['id' => $second->id, 'open' => true], ['id' => $first->id, 'open' => true]]);
    }

    public function test_the_parked_chat_coming_back_keeps_to_the_open_limit(): void
    {
        $me = $this->person();
        $chats = collect(range(1, Dock::MAX_OPEN + 1))->map(fn () => $this->chat()->openPrivate($me, $this->person()));
        $dock = Livewire::actingAs($me)->test(Dock::class);

        $chats->take(Dock::MAX_OPEN)->each(fn ($chat) => $dock->call('openConversation', $chat->id));
        $dock->call('toggleLauncher')->call('openConversation', $chats->last()->id);

        $open = collect($dock->get('tabs'))->where('open', true);
        $this->assertCount(Dock::MAX_OPEN, $open);
        $this->assertContains($chats->last()->id, $open->pluck('id'));
    }

    public function test_another_page_forgets_the_parked_chat(): void
    {
        [$first, $me] = $this->privateChat();

        Livewire::actingAs($me)->test(Dock::class)
            ->call('openConversation', $first->id)
            ->call('toggleLauncher')
            ->call('minimizeAll')
            ->call('toggleLauncher')
            ->assertSet('tabs', [['id' => $first->id, 'open' => false]]);
    }

    public function test_new_chat_opens_the_private_chat_as_an_open_tab(): void
    {
        $me = $this->person();
        $colleague = $this->person();

        $component = Livewire::actingAs($me)->test(Dock::class)->call('startWith', $colleague->id);

        $conversation = $this->chat()->openPrivate($me, $colleague);
        $component->assertSet('tabs', [['id' => $conversation->id, 'open' => true]])
            ->assertDispatched('chat-tabs-changed');
    }

    public function test_an_outsider_cannot_open_a_tab_on_someone_elses_chat_not_even_super_admin(): void
    {
        [$chat] = $this->privateChat();
        $boss = $this->person();
        $boss->assignRole(Role::findOrCreate('super-admin', 'web'));

        Livewire::actingAs($boss)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertForbidden();
    }

    public function test_sending_from_a_tab_tells_both_members_with_ids_only(): void
    {
        Event::fake([ChatConversationUpdated::class]);
        [$chat, $me, $colleague] = $this->privateChat();

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->set('draft', 'the contract is ready')
            ->call('send')
            ->assertSet('draft', '')
            ->assertSee('the contract is ready');

        $message = ChatMessage::query()->sole();
        Event::assertDispatched(ChatConversationUpdated::class, function (ChatConversationUpdated $e) use ($chat, $me, $colleague, $message) {
            $payload = json_encode($e->broadcastWith());

            return $e->conversationId === $chat->id
                && $e->messageId === $message->id
                && collect($e->userIds)->sort()->values()->all() === collect([$me->id, $colleague->id])->sort()->values()->all()
                && ! str_contains($payload, 'contract');
        });
    }

    public function test_a_message_is_kept_when_the_realtime_server_is_down(): void
    {
        Event::listen(ChatConversationUpdated::class, fn () => throw new RuntimeException('Reverb unreachable'));
        [$chat, $me] = $this->privateChat();

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->set('draft', 'still saved')
            ->call('send')
            ->assertHasNoErrors();

        $this->assertSame('still saved', ChatMessage::query()->sole()->body);
    }

    public function test_an_open_tab_marks_the_chat_read_and_a_minimised_one_shows_the_count(): void
    {
        [$chat, $me, $colleague] = $this->privateChat();
        $this->chat()->send($colleague, $chat, 'first-unread-line');
        $this->chat()->send($colleague, $chat, 'second-unread-line');

        Livewire::actingAs($me)->test(HeaderButton::class)->assertSee('2', false);

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => false])
            ->assertSeeHtml('data-testid="chat-tab"')
            ->assertDontSee('first-unread-line');
        $this->assertSame(2, $this->chat()->unreadCount($me, $chat));

        // Opening alone doesn't read it; being on screen does (chat.js calls seen()).
        $open = Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertSee('first-unread-line')
            ->assertSee('second-unread-line');
        $this->assertSame(2, $this->chat()->unreadCount($me, $chat));

        $open->call('seen');
        $this->assertSame(0, $this->chat()->unreadCount($me, $chat));
    }

    public function test_one_cannot_write_to_a_deactivated_colleague(): void
    {
        [$chat, $me, $colleague] = $this->privateChat();
        $this->deactivate($colleague);

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertDontSeeHtml('data-testid="chat-composer"')
            ->assertSee(__('hr_chat.ui.cannot_reply'));
    }

    public function test_the_chat_list_and_windows_cast_no_shadow_on_the_dock(): void
    {
        $views = base_path('modules/Hr/resources/views/chat/');

        $this->assertMatchesRegularExpression('/class="fixed z-\[9600\] flex flex-col overflow-hidden border border-line bg-surface-1\s/', (string) file_get_contents($views.'dock.blade.php'));
        $this->assertStringNotContainsString('shadow-overlay', (string) file_get_contents($views.'window.blade.php'));
    }

    public function test_every_chat_box_is_rounded_alike_on_all_four_corners(): void
    {
        foreach (['dock', 'window'] as $view) {
            $markup = (string) file_get_contents(base_path("modules/Hr/resources/views/chat/{$view}.blade.php"));

            $this->assertStringContainsString('rounded-xl', $markup);
            $this->assertStringNotContainsString('rounded-t-', $markup);
            $this->assertStringNotContainsString('border-b-0', $markup);
        }
    }

    public function test_every_chat_stays_on_the_bar_however_many_there_are(): void
    {
        $dock = Livewire::actingAs($this->person())->test(Dock::class);

        for ($i = 0; $i < 5; $i++) {
            $dock->call('startWith', $this->person()->id);
        }

        $dock->assertCount('tabs', 5)
            ->assertSee('md:w-[calc(100vw-2*var(--content-start)+var(--side-w)+0.5rem)]', false)
            ->assertViewHas('visible', fn ($visible): bool => $visible->count() === 5)
            ->assertDontSee('data-testid="chat-overflow"', false);

        $this->assertStringContainsString(
            '@container/chat-tab md:min-w-10 md:shrink md:grow-0 md:basis-44',
            (string) file_get_contents(base_path('modules/Hr/resources/views/chat/window.blade.php')),
        );
    }

    public function test_a_fourth_open_window_turns_the_one_furthest_from_the_launcher_into_a_tab(): void
    {
        $dock = Livewire::actingAs($this->person())->test(Dock::class);

        for ($i = 0; $i < 4; $i++) {
            $dock->call('startWith', $this->person()->id);
        }

        $this->assertSame([true, true, true, false], array_column($dock->get('tabs'), 'open'));

        $last = $dock->get('tabs')[3]['id'];
        $dock->call('toggle', $last);

        $this->assertSame([true, true, false, true], array_column($dock->get('tabs'), 'open'));
    }

    public function test_the_chat_fields_leave_their_focus_line_to_the_site_wide_rule(): void
    {
        foreach (['dock', 'page', 'window'] as $view) {
            $this->assertStringNotContainsString(
                'focus:ring',
                (string) file_get_contents(base_path("modules/Hr/resources/views/chat/{$view}.blade.php")),
            );
        }
    }
}
