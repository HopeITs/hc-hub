<?php

namespace Tests\Feature\Hr\Chat;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\Queue;
use Modules\Core\Models\User;
use Modules\Hr\Jobs\PushChatMessage;
use Modules\Hr\Models\ChatConversation;

/**
 * A new message on a person's devices while the site is closed: who is told,
 * what it says, and when it stays quiet.
 */
class ChatPushTest extends ChatTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['chat.enabled' => true]);
    }

    public function test_the_other_person_is_told_who_wrote_but_never_what(): void
    {
        $push = fakePushService();
        [$chat, $me, $other] = $this->privateChat();
        $this->device($me);
        $device = $this->device($other);

        $this->chat()->send($me, $chat, 'the salary is secret');

        $this->assertCount(1, $push->sent);
        $this->assertSame($device->id, $push->sent[0]['subscription_id']);
        $message = $push->sent[0]['message'];
        $this->assertSame(__('hr_chat.ui.new_message_from', ['name' => $me->employee->name]), $message['title']);
        $this->assertSame(route('hr.chat', ['c' => $chat->id]), $message['url']);
        $this->assertSame('hchub-chat-'.$chat->id, $message['tag']);
        $this->assertSame('chat', $message['category']);
        $this->assertStringNotContainsString('salary', (string) json_encode($message));
    }

    public function test_it_is_written_in_the_readers_language(): void
    {
        $push = fakePushService();
        [$chat, $me, $other] = $this->privateChat();
        $this->device($other);
        $other->forceFill(['locale' => 'ar'])->save();

        $this->chat()->send($me, $chat, 'hello');

        $this->assertSame(__('hr_chat.ui.push_body', [], 'ar'), $push->sent[0]['message']['body']);
        $this->assertSame('en', app()->getLocale());
    }

    public function test_only_people_with_a_device_get_a_job_and_only_for_new_messages(): void
    {
        Queue::fake();
        fakePushService();
        [$me, $withDevice, $without] = [$this->person(), $this->person(), $this->person()];
        $group = $this->groupService()->create($me, 'Team', [$withDevice->id, $without->id]);
        $this->device($me);
        $this->device($withDevice);
        $this->groupService()->rename($me, $group, 'New name');
        Queue::assertNotPushed(PushChatMessage::class);

        $first = $this->chat()->send($me, $group, 'one');
        $this->chat()->send($me, $group, 'two');

        // The second message rides on the job already waiting.
        Queue::assertPushed(PushChatMessage::class, 1);
        Queue::assertPushed(fn (PushChatMessage $job): bool => $job->userId === $withDevice->id && $job->messageId === $first->id && $job->delay === 5);
    }

    public function test_nothing_is_sent_once_read_muted_deleted_or_left(): void
    {
        $push = fakePushService();
        [$chat, $me, $other] = $this->privateChat();
        $message = $this->chat()->send($me, $chat, 'hello');
        $this->device($other);

        $this->chat()->mute($other, $chat, 1);
        $this->deliver($chat, $message->id, $other);
        $this->chat()->mute($other, $chat, 0);

        $this->chat()->markRead($other, $chat, $message->id);
        $this->deliver($chat, $message->id, $other);

        // An unread older message does not stand in for a deleted one.
        $chat->participantFor($other)?->forceFill(['last_read_message_id' => null])->save();
        $this->deliver($chat, $message->id + 1, $other);

        $this->deliver($chat, $message->id, $this->device($this->person())->user);
        $this->assertSame([], $push->sent);

        $this->deliver($chat, $message->id, $other);
        $this->assertCount(1, $push->sent);
    }

    public function test_quiet_hours_hold_it_until_they_end(): void
    {
        $push = fakePushService();
        [$chat, $me, $other] = $this->privateChat();
        $message = $this->chat()->send($me, $chat, 'late');
        $this->device($other);
        $other->notificationPreference()->create(['quiet_hours' => true, 'quiet_start' => '22:00', 'quiet_end' => '07:00']);
        $this->travelTo(now()->setTime(23, 0));
        Queue::fake();

        $this->deliver($chat, $message->id, $other);

        $this->assertSame([], $push->sent);
        Queue::assertPushed(fn (PushChatMessage $job): bool => $job->afterQuietHours
            && $job->delay->equalTo(now()->addDay()->setTime(7, 0))
            && $job->uniqueFor >= 8 * 3600);

        $this->travelTo(now()->addDay()->setTime(7, 0));
        $this->deliver($chat, $message->id, $other);
        $this->assertCount(1, $push->sent);
    }

    public function test_a_person_who_turned_previews_off_sees_no_name(): void
    {
        $push = fakePushService();
        [$chat, $me, $other] = $this->privateChat();
        $this->device($other);
        $other->notificationPreference()->create(['previews' => false]);

        $this->chat()->send($me, $chat, 'hello');

        $this->assertSame(config('app.name'), $push->sent[0]['message']['title']);
    }

    private function device(User $user): PushSubscription
    {
        return PushSubscription::factory()->for($user)->create();
    }

    private function deliver(ChatConversation $chat, int $messageId, User $user): void
    {
        // Preferences are read once per request or job.
        app()->forgetScopedInstances();
        app()->call([new PushChatMessage($chat->id, $messageId, $user->id), 'handle']);
    }
}
