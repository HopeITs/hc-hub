<?php

namespace Tests\Feature\Hr\Chat;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Modules\Core\Models\User;
use Modules\Hr\Events\ChatConversationUpdated;
use Modules\Hr\Livewire\Chat\Dock;
use Modules\Hr\Livewire\Chat\GroupInfo;
use Modules\Hr\Livewire\Chat\NewGroup;
use Modules\Hr\Livewire\Chat\Page;
use Modules\Hr\Livewire\Chat\Window;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Models\ChatParticipant;

/**
 * Stage 6: making a group, and its info panel (name, photo, members, admins,
 * leaving). The rules themselves are covered in ChatGroupsTest.
 */
class ChatGroupScreensTest extends ChatTestCase
{
    public function test_a_group_is_made_by_picking_people_then_naming_it(): void
    {
        [$me, $a, $b] = [$this->person(), $this->person(), $this->person()];

        Livewire::actingAs($me)->test(NewGroup::class)
            ->call('togglePerson', $a->id)
            ->call('togglePerson', $b->id)
            ->call('togglePerson', $b->id)
            ->assertSet('picked', [$a->id])
            ->call('next')
            ->assertSet('naming', true)
            ->set('title', 'Contract review')
            ->call('create')
            ->assertHasNoErrors()
            ->assertDispatched('chat-group-created');

        $group = ChatConversation::query()->where('type', ChatConversation::TYPE_GROUP)->sole();
        $this->assertSame('Contract review', $group->title);
        $this->assertEqualsCanonicalizing([$me->id, $a->id], $group->activeParticipants()->pluck('user_id')->all());
        $this->assertTrue($group->participantFor($me)?->isOwner());
    }

    public function test_a_group_needs_people_and_a_name(): void
    {
        $me = $this->person();
        $other = $this->person();

        Livewire::actingAs($me)->test(NewGroup::class)
            ->call('next')
            ->assertHasErrors('members')
            ->assertSet('naming', false)
            ->call('togglePerson', $other->id)
            ->call('next')
            ->call('create')
            ->assertHasErrors('title');

        $this->assertSame(0, ChatConversation::query()->count());
    }

    public function test_the_new_group_opens_where_it_was_made(): void
    {
        [$group, $owner] = $this->group();

        Livewire::actingAs($owner)->test(Dock::class)
            ->call('toggleLauncher')
            ->call('showNewGroup')
            ->assertSeeLivewire(NewGroup::class)
            ->call('groupCreated', $group->id)
            ->assertSet('launcherOpen', false)
            ->assertSet('tabs', [['id' => $group->id, 'open' => true]]);

        Livewire::actingAs($owner)->test(Page::class)
            ->call('showNewGroup')
            ->call('groupCreated', $group->id)
            ->assertSet('creatingGroup', false)
            ->assertSet('conversationId', $group->id);

        // Made elsewhere: neither takes it over.
        Livewire::actingAs($owner)->test(Dock::class)->call('groupCreated', $group->id)->assertSet('tabs', []);
        Livewire::actingAs($owner)->test(Page::class)->call('groupCreated', $group->id)->assertSet('conversationId', null);
    }

    public function test_a_new_group_starts_from_the_chat_settings(): void
    {
        Livewire::actingAs($this->person())->test(Dock::class)
            ->call('toggleLauncher')
            ->assertDontSeeHtml('data-testid="chat-new-group-open"')
            ->call('showSettings')
            ->assertSeeHtml('data-testid="chat-new-group-open"')
            ->call('showNewGroup')
            ->assertSeeLivewire(NewGroup::class)
            ->call('closeNewGroup')
            ->assertSet('launcherMode', 'settings');
    }

    public function test_only_a_group_has_an_info_panel(): void
    {
        [$group, $owner] = $this->group();
        [$private, $me] = $this->privateChat();

        Livewire::actingAs($owner)->test(Window::class, ['conversationId' => $group->id, 'open' => true])
            ->call('showInfo')
            ->assertSeeLivewire(GroupInfo::class)
            ->call('hideInfo')
            ->assertDontSeeLivewire(GroupInfo::class);

        Livewire::actingAs($me)->test(Window::class, ['conversationId' => $private->id, 'open' => true])
            ->assertDontSee('data-testid="chat-group-open"', false)
            ->call('showInfo')
            ->assertSet('infoOpen', false);
    }

    public function test_someone_outside_the_group_cannot_open_its_info(): void
    {
        [$group] = $this->group();

        Livewire::actingAs($this->person())->test(GroupInfo::class, ['conversationId' => $group->id])->assertForbidden();
    }

    public function test_the_owner_renames_the_group_and_adds_people(): void
    {
        [$group, $owner, $member] = $this->group();
        $new = $this->person();

        $info = Livewire::actingAs($owner)->test(GroupInfo::class, ['conversationId' => $group->id])
            ->call('startRenaming')
            ->assertSet('title', 'Team')
            ->set('title', 'Aleppo team')
            ->call('rename')
            ->assertSet('renaming', false)
            ->assertSee('Aleppo team')
            ->call('showAdd');

        // Members already in are not offered again.
        $this->assertSame([$new->id], $info->viewData('people')->pluck('id')->all());

        $info->call('togglePerson', $new->id)->call('addPicked')->assertSet('screen', 'info');

        $this->assertNotNull($group->fresh()->participantFor($new));
        $this->assertNotNull($group->fresh()->participantFor($member));
    }

    public function test_the_owner_makes_a_member_an_admin_changes_the_rights_and_takes_them_back(): void
    {
        [$group, $owner, $member] = $this->group();

        $info = Livewire::actingAs($owner)->test(GroupInfo::class, ['conversationId' => $group->id])
            ->call('openMember', $member->id)
            ->assertSet('rights.can_add_members', true)
            ->assertSet('rights.can_add_admins', false)
            ->set('rights.can_remove_members', false)
            ->call('saveAdmin')
            ->assertSet('screen', 'info');

        $admin = $group->participantFor($member);
        $this->assertTrue($admin?->isAdmin());
        $this->assertTrue($admin->hasRight('can_add_members'));
        $this->assertFalse($admin->hasRight('can_remove_members'));

        $info->call('openMember', $member->id)
            ->assertSet('rights.can_remove_members', false)
            ->call('dismissAdmin');

        $this->assertSame(ChatParticipant::ROLE_MEMBER, $group->participantFor($member)?->role);
    }

    public function test_a_plain_member_is_offered_nothing_and_refused_everything(): void
    {
        [$group, $owner, $member] = $this->group();
        $third = $this->person();
        $this->groupService()->addMembers($owner, $group, [$third->id]);

        Livewire::actingAs($member)->test(GroupInfo::class, ['conversationId' => $group->id])
            ->assertDontSee('data-testid="chat-rename"', false)
            ->assertDontSee('data-testid="chat-add-members"', false)
            ->assertSee('data-testid="chat-leave"', false)
            ->call('openMember', $third->id)
            ->assertSet('screen', 'info')
            ->set('title', 'Mine now')
            ->call('rename')
            ->assertHasErrors('group');

        $this->assertSame('Team', $group->fresh()->title);
    }

    public function test_a_removed_member_hears_of_it_and_their_chat_empties(): void
    {
        [$group, $owner, $member] = $this->group();
        $this->chat()->send($owner, $group, 'for members only');
        $window = Livewire::actingAs($member)->test(Window::class, ['conversationId' => $group->id, 'open' => true])
            ->assertSee('for members only');
        $page = Livewire::actingAs($member)->test(Page::class, ['conversationId' => $group->id])->assertSet('conversationId', $group->id);

        Event::fake([ChatConversationUpdated::class]);

        Livewire::actingAs($owner)->test(GroupInfo::class, ['conversationId' => $group->id])
            ->call('openMember', $member->id)
            ->call('ask', 'remove')
            ->assertSee('data-testid="chat-ask"', false)
            ->call('removeMember')
            ->assertSet('screen', 'info');

        $this->assertNull($group->participantFor($member));
        Event::assertDispatched(ChatConversationUpdated::class, fn (ChatConversationUpdated $event): bool => in_array($member->id, $event->userIds, true)
            && in_array($owner->id, $event->userIds, true));

        $this->actingAs($member);
        $window->call('$refresh')->assertOk()->assertDontSee('for members only');
        $page->call('$refresh')->assertOk()->assertSet('conversationId', null);
    }

    public function test_leaving_passes_the_group_on_and_closes_the_tab(): void
    {
        [$group, $owner, $member] = $this->group();

        Livewire::actingAs($owner)->test(GroupInfo::class, ['conversationId' => $group->id])
            ->call('ask', 'leave')
            ->assertSee(__('hr_chat.ui.leave_owner_hint'))
            ->call('leave')
            ->assertDispatched('chat-left', conversationId: $group->id);

        $this->assertTrue($group->fresh()->participantFor($member)?->isOwner());

        Livewire::actingAs($member)->test(Dock::class)
            ->call('openConversation', $group->id)
            ->dispatch('chat-left', conversationId: $group->id)
            ->assertSet('tabs', []);
    }

    public function test_a_group_photo_is_kept_encrypted_and_shown_to_members_only(): void
    {
        [$group, $owner, $member] = $this->group();

        $this->actingAs($owner)
            ->postJson(route('hr.chat.photo.store', $group), ['photo' => UploadedFile::fake()->image('team.png', 900, 600)])
            ->assertOk();

        $path = (string) $group->fresh()->photo_path;
        $this->assertStringStartsNotWith("\xFF\xD8", (string) Storage::disk('chat-files')->get($path));

        $photo = $this->actingAs($member)->get(route('hr.chat.photo.show', $group))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringStartsWith("\xFF\xD8", (string) $photo->getContent());
        $this->actingAs($this->person())->get(route('hr.chat.photo.show', $group))->assertForbidden();

        Livewire::actingAs($owner)->test(GroupInfo::class, ['conversationId' => $group->id])->call('removePhoto');
        $this->assertNull($group->fresh()->photo_path);
        Storage::disk('chat-files')->assertMissing($path);
    }

    public function test_the_photo_needs_the_right_and_a_real_image(): void
    {
        [$group, $owner, $member] = $this->group();

        $this->actingAs($member)
            ->postJson(route('hr.chat.photo.store', $group), ['photo' => UploadedFile::fake()->image('team.png')])
            ->assertForbidden();
        $this->actingAs($owner)
            ->postJson(route('hr.chat.photo.store', $group), ['photo' => UploadedFile::fake()->createWithContent('team.png', 'not an image')])
            ->assertJsonValidationErrorFor('photo');

        $this->assertNull($group->fresh()->photo_path);
    }

    /** @return array{0: ChatConversation, 1: User, 2: User} the group, its owner and a member */
    private function group(): array
    {
        $owner = $this->person();
        $member = $this->person();

        return [$this->groupService()->create($owner, 'Team', [$member->id]), $owner, $member];
    }
}
