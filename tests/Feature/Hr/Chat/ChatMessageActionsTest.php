<?php

namespace Tests\Feature\Hr\Chat;

use Livewire\Livewire;
use Modules\Hr\Livewire\Chat\Window;
use Modules\Hr\Models\ChatMessage;

/**
 * Stage 5: a message's menu in the chat window — reply, edit, delete for me
 * or for everyone — and the bar above the composer.
 */
class ChatMessageActionsTest extends ChatTestCase
{
    public function test_a_reply_is_sent_as_an_answer_and_shows_its_quote(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $question = $this->chat()->send($other, $chat, 'Where is the file?');

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->call('replyTo', $question->id)
            ->assertSet('replyToId', $question->id)
            ->assertSee('data-testid="chat-reply-bar"', false)
            ->assertDispatched('chat-composer-focus')
            ->set('draft', 'On the shared drive')
            ->call('send')
            ->assertSet('replyToId', null)
            ->assertSet('draft', '')
            ->assertDontSee('data-testid="chat-reply-bar"', false)
            ->assertSee('data-testid="chat-reply-quote"', false);

        $answer = ChatMessage::query()->latest('id')->first();
        $this->assertSame($question->id, $answer->reply_to_id);
        $this->assertSame('On the shared drive', $answer->body);
    }

    public function test_one_cannot_reply_to_a_message_of_another_chat(): void
    {
        [$chat, $me] = $this->privateChat();
        [$foreign, $stranger] = $this->privateChat();
        $secret = $this->chat()->send($stranger, $foreign, 'not yours');

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->call('replyTo', $secret->id)
            ->assertNotFound();
    }

    public function test_editing_puts_the_text_in_the_composer_and_saves_it_in_place(): void
    {
        [$chat, $me] = $this->privateChat();
        $message = $this->chat()->send($me, $chat, 'See you at 9');

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->call('startEdit', $message->id)
            ->assertSet('editingId', $message->id)
            ->assertSet('draft', 'See you at 9')
            ->assertSee('data-testid="chat-edit-bar"', false)
            ->set('draft', 'See you at 10')
            ->call('send')
            ->assertSet('editingId', null)
            ->assertSet('draft', '')
            ->assertSee(__('hr_chat.ui.edited'));

        $this->assertSame(1, ChatMessage::query()->count());
        $this->assertSame('See you at 10', $message->fresh()->body);
        $this->assertNotNull($message->fresh()->edited_at);
    }

    public function test_cancelling_an_edit_empties_the_composer_and_changes_nothing(): void
    {
        [$chat, $me] = $this->privateChat();
        $message = $this->chat()->send($me, $chat, 'original');

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->call('startEdit', $message->id)
            ->call('cancelEdit')
            ->assertSet('editingId', null)
            ->assertSet('draft', '');

        $this->assertSame('original', $message->fresh()->body);
        $this->assertNull($message->fresh()->edited_at);
    }

    public function test_someone_elses_message_cannot_be_edited(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $theirs = $this->chat()->send($other, $chat, 'mine, not yours');

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->call('startEdit', $theirs->id)
            ->assertSet('editingId', null)
            ->assertSet('draft', '');

        $this->assertSame('mine, not yours', $theirs->fresh()->body);
    }

    public function test_up_arrow_edits_ones_latest_own_message_not_a_forwarded_copy(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $mine = $this->chat()->send($me, $chat, 'my latest');
        $this->chat()->send($other, $chat, 'their reply');
        $source = $this->chat()->send($other, $chat, 'forward me');
        $this->chat()->forward($me, [$source], [$chat]);

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->call('editLast')
            ->assertSet('editingId', $mine->id)
            ->assertSet('draft', 'my latest');
    }

    public function test_delete_for_me_hides_it_only_from_me(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $message = $this->chat()->send($other, $chat, 'good morning');

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertSee('good morning')
            ->call('deleteForMe', $message->id)
            ->assertDontSee('good morning');

        Livewire::actingAs($other)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertSee('good morning');
    }

    public function test_delete_for_everyone_removes_ones_own_message_and_the_bar_pointing_at_it(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $message = $this->chat()->send($me, $chat, 'oops');

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->call('startEdit', $message->id)
            ->call('deleteForEveryone', $message->id)
            ->assertSet('editingId', null)
            ->assertSet('draft', '')
            ->assertDontSee('oops');

        $this->assertNull(ChatMessage::query()->find($message->id));

        Livewire::actingAs($other)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertDontSee('oops');
    }

    public function test_in_a_private_chat_the_other_persons_message_is_deleted_only_for_me(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $theirs = $this->chat()->send($other, $chat, 'stays for them');

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertSee('&quot;everyone&quot;:false', false)
            ->call('deleteForEveryone', $theirs->id)
            ->assertHasErrors('draft');

        $this->assertNotNull(ChatMessage::query()->find($theirs->id));
    }

    public function test_a_group_owner_may_delete_a_members_message_for_everyone(): void
    {
        $owner = $this->person();
        $member = $this->person();
        $group = $this->groupService()->create($owner, 'Team', [$member->id]);
        $message = $this->chat()->send($member, $group, 'off topic');

        Livewire::actingAs($owner)->test(Window::class, ['conversationId' => $group->id, 'open' => true])
            ->call('deleteForEveryone', $message->id)
            ->assertHasNoErrors();

        $this->assertNull(ChatMessage::query()->find($message->id));
    }

    public function test_a_reply_bar_disappears_when_its_message_is_deleted_meanwhile(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $message = $this->chat()->send($other, $chat, 'soon gone');

        $window = Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->call('replyTo', $message->id);

        $this->chat()->deleteForEveryone($other, $message);

        $window->call('$refresh')
            ->assertSet('replyToId', null)
            ->assertDontSee('data-testid="chat-reply-bar"', false);
    }

    public function test_going_to_an_older_replied_message_shows_enough_history(): void
    {
        [$chat, $me, $other] = $this->privateChat();
        $old = $this->chat()->send($other, $chat, 'the very first');

        foreach (range(1, 40) as $i) {
            $this->chat()->send($me, $chat, "filler {$i}");
        }

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $chat->id, 'open' => true])
            ->assertDontSee('the very first')
            ->call('showMessage', $old->id)
            ->assertSee('the very first');
    }
}
