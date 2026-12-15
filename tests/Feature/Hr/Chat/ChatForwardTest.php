<?php

namespace Tests\Feature\Hr\Chat;

use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Modules\Hr\Livewire\Chat\Forward;
use Modules\Hr\Livewire\Chat\Page;
use Modules\Hr\Livewire\Chat\Window;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Models\ChatMessage;

/**
 * Stage 7: "Forward to…" — one or several messages into one or several
 * chats, with the sender's name or without, and a comment.
 */
class ChatForwardTest extends ChatTestCase
{
    public function test_the_menu_offers_forward_and_select(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $this->chat()->send($other, $chat, 'pass this on');

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertSee('data-testid="chat-menu-forward"', false)
            ->assertSee('data-testid="chat-menu-select"', false)
            ->assertSee('data-testid="chat-select-bar"', false);
    }

    public function test_forwarding_to_one_chat_names_the_author_and_opens_that_chat(): void
    {
        [$source, $me, $author] = $this->privateChat();
        $original = $this->chat()->send($author, $source, 'the plan');
        $target = $this->chat()->openPrivate($me, $this->person());

        Livewire::actingAs($me)->test(Forward::class)
            ->dispatch('chat-forward', messageIds: [$original->id])
            ->assertSet('open', true)
            ->set('targets', ['c:'.$target->id])
            ->call('send')
            ->assertHasNoErrors()
            ->assertSet('open', false)
            ->assertDispatched('chat-open', conversationId: $target->id);

        $copy = $this->only($target);
        $this->assertSame('the plan', $copy->body);
        $this->assertSame($me->id, $copy->sender_id);
        $this->assertSame($author->id, $copy->forwarded_from_user_id);
    }

    public function test_the_full_page_switches_to_the_chat_a_forward_went_to(): void
    {
        [$source, $me] = $this->privateChat();
        $target = $this->chat()->openPrivate($me, $this->person());

        Livewire::actingAs($me)->test(Page::class, ['conversationId' => $source->id])
            ->dispatch('chat-open', conversationId: $target->id)
            ->assertSet('conversationId', $target->id);
    }

    public function test_several_messages_go_in_their_original_order_to_several_chats_after_the_comment(): void
    {
        [$source, $me, $other] = $this->privateChat();
        $first = $this->chat()->send($other, $source, 'first');
        $second = $this->chat()->send($me, $source, 'second');
        $one = $this->chat()->openPrivate($me, $this->person());
        $group = $this->groupService()->create($me, 'Team', [$this->person()->id]);

        Livewire::actingAs($me)->test(Forward::class)
            // Picked in the other order: they still go oldest first.
            ->call('start', [$second->id, $first->id])
            ->set('targets', ['c:'.$one->id, 'c:'.$group->id])
            ->set('comment', 'FYI')
            ->call('send')
            ->assertHasNoErrors()
            ->assertDispatched('toast-show')
            ->assertNotDispatched('chat-open');

        foreach ([$one, $group] as $target) {
            $bodies = $target->messages()->where('type', '!=', ChatMessage::TYPE_SERVICE)->orderBy('id')->get()->map(fn (ChatMessage $m) => $m->body)->all();
            $this->assertSame(['FYI', 'first', 'second'], $bodies);
        }
    }

    public function test_hiding_the_sender_makes_the_copy_read_as_ones_own(): void
    {
        [$source, $me, $author] = $this->privateChat();
        $original = $this->chat()->send($author, $source, 'quietly', [UploadedFile::fake()->createWithContent('notes.txt', 'abc')]);
        $target = $this->chat()->openPrivate($me, $this->person());

        Livewire::actingAs($me)->test(Forward::class)
            ->call('start', [$original->id])
            ->set('targets', ['c:'.$target->id])
            ->set('hideSender', true)
            ->call('send');

        $copy = $this->only($target);
        $this->assertNull($copy->forwarded_from_user_id);
        $this->assertTrue($copy->forward_hidden);
        $this->assertSame('notes.txt', $copy->attachments->sole()->original_name);
    }

    public function test_searching_finds_a_colleague_with_no_chat_yet_and_one_is_opened(): void
    {
        [$source, $me, $other] = $this->privateChat();
        $original = $this->chat()->send($other, $source, 'hello there');
        $new = $this->person();

        Livewire::actingAs($me)->test(Forward::class)
            ->call('start', [$original->id])
            ->assertDontSee('value="u:'.$new->id.'"', false)
            ->set('search', $new->employee->first_name_en)
            ->assertSee('value="u:'.$new->id.'"', false)
            ->set('targets', ['u:'.$new->id])
            ->call('send')
            ->assertHasNoErrors();

        $this->assertSame('hello there', $this->only($this->chat()->openPrivate($me, $new))->body);
    }

    public function test_messages_one_cannot_see_are_never_forwarded(): void
    {
        [$mine, $me, $other] = $this->privateChat();
        [$foreign, $stranger] = $this->privateChat();
        $secret = $this->chat()->send($stranger, $foreign, 'not yours');
        $deleted = $this->chat()->send($other, $mine, 'deleted for me');
        $this->chat()->deleteForMe($me, $deleted);

        Livewire::actingAs($me)->test(Forward::class)
            ->call('start', [$secret->id, $deleted->id])
            ->assertSet('open', false)
            ->assertSet('messageIds', []);
    }

    public function test_a_chat_one_is_not_in_is_refused_and_nothing_is_sent_anywhere(): void
    {
        [$source, $me, $other] = $this->privateChat();
        $original = $this->chat()->send($other, $source, 'mine to pass');
        [$foreign] = $this->privateChat();

        Livewire::actingAs($me)->test(Forward::class)
            ->call('start', [$original->id])
            ->set('targets', ['u:'.$this->person()->id, 'c:'.$foreign->id])
            ->call('send')
            ->assertHasErrors('forward')
            ->assertSet('open', true);

        $this->assertSame(1, ChatMessage::query()->count());
        $this->assertSame(2, ChatConversation::query()->count());
    }

    public function test_a_deactivated_colleague_is_not_offered_and_cannot_receive_a_forward(): void
    {
        [$source, $me, $other] = $this->privateChat();
        $original = $this->chat()->send($other, $source, 'too late');
        $gone = $this->person();
        $closed = $this->chat()->openPrivate($me, $gone);
        $this->deactivate($gone);

        Livewire::actingAs($me)->test(Forward::class)
            ->call('start', [$original->id])
            ->assertSee('value="c:'.$source->id.'"', false)
            ->assertDontSee('value="c:'.$closed->id.'"', false)
            ->set('targets', ['u:'.$gone->id])
            ->call('send')
            ->assertHasErrors('forward');

        $this->assertSame(0, $closed->messages()->count());
    }

    private function only(ChatConversation $chat): ChatMessage
    {
        return ChatMessage::query()->with('attachments')->where('conversation_id', $chat->id)->sole();
    }
}
