<?php

namespace Tests\Feature\Hr\Chat;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Livewire\Chat\Dock;
use Modules\Hr\Livewire\Chat\Page;
use Modules\Hr\Livewire\Chat\Window;
use Modules\Hr\Support\Chat\ChatDirectory;

/**
 * Stage 8: a person's own settings for a chat (pinned, muted), and finding
 * messages from the chats list or inside one chat. How the encrypted index
 * matches words is covered in ChatSearchTest.
 */
class ChatOptionsTest extends ChatTestCase
{
    public function test_a_pinned_chat_stays_on_top_for_the_person_who_pinned_it_only(): void
    {
        [$older, $me, $other] = $this->privateChat();
        $this->chat()->send($other, $older, 'older');
        $newer = $this->chat()->openPrivate($me, $this->person());
        $this->travel(1)->minutes();
        $this->chat()->send($me, $newer, 'newer');
        $this->assertSame([$newer->id, $older->id], $this->listOf($me));

        $dock = Livewire::actingAs($me)->test(Dock::class)
            ->call('pin', $older->id, true)
            ->assertDispatched('chat-updated', conversationId: $older->id, kind: 'settings');
        $this->assertSame([$older->id, $newer->id], $this->listOf($me));
        $this->assertNull($older->participantFor($other)?->pinned_at);

        $dock->call('pin', $older->id, false);
        $this->assertSame([$newer->id, $older->id], $this->listOf($me));
    }

    public function test_counting_unread_chats_loads_nothing_but_the_count(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $this->chat()->send($other, $chat, 'hello');

        DB::enableQueryLog();
        $this->assertSame(1, app(ChatDirectory::class)->unreadChats($me));
        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_a_muted_chat_gives_no_notice_or_badge_until_the_time_is_up(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $this->chat()->send($other, $chat, 'hello');
        $directory = app(ChatDirectory::class);
        $dock = Livewire::actingAs($me)->test(Dock::class);

        $dock->call('mute', $chat->id, '1h');
        $this->assertSame(0, $directory->unreadChats($me));
        $dock->call('onUpdated', $chat->id, 'message', $other->id)->assertNotDispatched('chat-notify');

        $this->travel(61)->minutes();
        $this->assertSame(1, $directory->unreadChats($me));

        $dock->call('mute', $chat->id, 'always');
        $this->travel(3)->years();
        $this->assertTrue($chat->participantFor($me)?->isMuted());

        $dock->call('mute', $chat->id, 'off');
        $this->assertFalse($chat->participantFor($me)?->isMuted());
        $this->assertFalse($chat->participantFor($other)?->isMuted());
    }

    public function test_the_list_and_the_open_chat_carry_their_options(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $this->chat()->send($other, $chat, 'hello');
        $this->chat()->pin($me, $chat, true);
        $this->chat()->mute($me, $chat, 8);

        Livewire::actingAs($me)->test(Page::class)
            ->assertSee('data-testid="chat-pinned"', false)
            ->assertSee('data-testid="chat-muted"', false)
            ->assertSee(json_encode(['id' => $chat->id, 'pinned' => true, 'muted' => true]));
        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertSee(json_encode(['id' => $chat->id, 'pinned' => true, 'muted' => true, 'search' => true]));
    }

    public function test_options_of_a_chat_one_is_not_in_are_refused(): void
    {
        [$chat] = $this->privateChat();
        $stranger = $this->person();

        Livewire::actingAs($stranger)->test(Dock::class)->call('pin', $chat->id, true)->assertForbidden();
        Livewire::actingAs($stranger)->test(Dock::class)->call('mute', $chat->id, '1h')->assertForbidden();
    }

    public function test_searching_the_list_finds_messages_in_ones_own_chats_and_opens_there(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $hit = $this->chat()->send($other, $chat, 'The Aleppo contract is signed');
        $this->chat()->send($other, $chat, 'See you tomorrow');
        $group = $this->groupService()->create($me, 'Finance', [$other->id]);
        $file = $this->chat()->send($me, $group, null, [UploadedFile::fake()->createWithContent('contract-2026.txt', 'x')]);
        [$foreign, $stranger] = $this->privateChat();
        $this->chat()->send($stranger, $foreign, 'their contract');

        $dock = Livewire::actingAs($me)->test(Dock::class)
            ->call('toggleLauncher')
            ->set('search', 'contract')
            ->assertSee('The Aleppo contract is signed')
            ->assertDontSee('their contract');

        $found = $dock->viewData('found');
        $this->assertSame([$file->id, $hit->id], $found->pluck('id')->all());
        $this->assertSame('Finance', $found[0]['title']);
        $this->assertSame('contract-2026.txt', $found[0]['text']);

        $dock->call('openMessage', $chat->id, $hit->id)
            ->assertSet('tabs', [['id' => $chat->id, 'open' => true]])
            ->assertDispatched('chat-jump', conversationId: $chat->id, messageId: $hit->id);

        Livewire::actingAs($me)->test(Page::class)
            ->set('search', 'contract')
            ->call('openMessage', $chat->id, $hit->id)
            ->assertSet('conversationId', $chat->id)
            ->assertDispatched('chat-jump', conversationId: $chat->id, messageId: $hit->id);
    }

    public function test_searching_inside_a_chat_looks_there_only(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $here = $this->chat()->send($other, $chat, 'budget is ready');
        $elsewhere = $this->chat()->openPrivate($me, $this->person());
        $this->chat()->send($me, $elsewhere, 'budget for another');

        $window = Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->call('openSearch')
            ->set('find', 'budget');
        $this->assertSame([$here->id], $window->viewData('found')->pluck('id')->all());

        $window->set('find', 'nothing like it')
            ->assertSee(__('hr_chat.ui.no_messages_found'))
            ->call('closeSearch')
            ->assertDontSee('data-testid="chat-search"', false);
    }

    /** @return list<int> the chats list, in order */
    private function listOf(User $viewer): array
    {
        return app(ChatDirectory::class)->conversations($viewer)->pluck('id')->all();
    }
}
