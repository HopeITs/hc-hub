<?php

namespace Modules\Hr\Livewire\Chat;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Models\ChatConversation;
use Modules\Hr\Models\ChatParticipant;
use Modules\Hr\Support\Chat\ChatDirectory;
use Modules\Hr\Support\Chat\ChatGroupService;

/**
 * A group's info, over its chat: name, photo, members and their roles, and
 * leaving. What each person may do follows ChatConversationPolicy and
 * ChatGroupService; the screen only hides what would be refused, and every
 * action is checked there again.
 */
class GroupInfo extends Component
{
    use PicksPeople;

    #[Locked]
    public int $conversationId;

    /** 'info', 'add' (more members) or 'member' (one member: rights, removing). */
    #[Locked]
    public string $screen = 'info';

    /** The member open on the 'member' screen (a user id). */
    #[Locked]
    public ?int $memberId = null;

    /** @var array<string, bool> the rights ticked on the 'member' screen */
    public array $rights = [];

    public bool $renaming = false;

    public string $title = '';

    /** The question showing: 'leave', 'remove' (the open member) or none. */
    #[Locked]
    public ?string $asking = null;

    public function mount(int $conversationId): void
    {
        $this->conversationId = $conversationId;
        Gate::forUser($this->viewer())->authorize('view', $this->group());
    }

    public function back(): void
    {
        $this->resetErrorBag();
        $this->reset('screen', 'memberId', 'rights', 'picked', 'peopleSearch', 'asking', 'renaming');
    }

    public function startRenaming(): void
    {
        $this->title = (string) $this->group()->title;
        $this->renaming = true;
    }

    public function rename(ChatGroupService $groups): void
    {
        if ($this->attempt(fn () => $groups->rename($this->viewer(), $this->group(), $this->title))) {
            $this->renaming = false;
        }
    }

    public function removePhoto(ChatGroupService $groups): void
    {
        $this->attempt(fn () => $groups->setPhoto($this->viewer(), $this->group(), null));
    }

    public function showAdd(): void
    {
        $this->back();
        $this->screen = 'add';
    }

    public function addPicked(ChatGroupService $groups): void
    {
        if ($this->picked === []) {
            $this->addError('members', __('hr_chat.errors.members_required'));

            return;
        }

        if ($this->attempt(fn () => $groups->addMembers($this->viewer(), $this->group(), $this->pickedIds()))) {
            $this->back();
        }
    }

    public function openMember(int $userId, ChatGroupService $groups): void
    {
        $group = $this->group();
        $member = $group->participantFor($userId);

        if (! $member || $this->abilities($groups, $group, $member) === []) {
            return;
        }

        $this->back();
        $this->screen = 'member';
        $this->memberId = $userId;

        // A new admin starts with every right but adding admins, as far as
        // the person promoting holds them.
        $mine = $group->participantFor($this->viewer());
        $this->rights = $member->isAdmin()
            ? $member->rights()
            : collect(ChatParticipant::RIGHTS)
                ->mapWithKeys(fn (string $right): array => [$right => $right !== 'can_add_admins' && (bool) $mine?->hasRight($right)])
                ->all();
    }

    public function saveAdmin(ChatGroupService $groups): void
    {
        if ($this->attempt(fn () => $groups->promote($this->viewer(), $this->group(), $this->openedMember(), $this->rights))) {
            $this->back();
        }
    }

    public function dismissAdmin(ChatGroupService $groups): void
    {
        if ($this->attempt(fn () => $groups->demote($this->viewer(), $this->group(), $this->openedMember()))) {
            $this->back();
        }
    }

    public function ask(string $question): void
    {
        $this->asking = in_array($question, ['leave', 'remove'], true) ? $question : null;
    }

    public function cancelAsking(): void
    {
        $this->asking = null;
    }

    public function removeMember(ChatGroupService $groups): void
    {
        $this->asking = null;

        if ($this->attempt(fn () => $groups->removeMember($this->viewer(), $this->group(), $this->openedMember()))) {
            $this->back();
        }
    }

    public function leave(ChatGroupService $groups): void
    {
        $this->asking = null;

        if ($this->attempt(fn () => $groups->leave($this->viewer(), $this->group()))) {
            // Its tab goes, or the full page goes back to the list.
            $this->dispatch('chat-left', conversationId: $this->conversationId);
        }
    }

    #[On('chat-updated')]
    public function onUpdated(int $conversationId = 0): void
    {
        if ($conversationId !== $this->conversationId) {
            $this->skipRender();
        }
    }

    public function render(ChatDirectory $directory, ChatGroupService $groups): View
    {
        $viewer = $this->viewer();
        $group = $this->group();

        // Left or removed meanwhile: nothing to show (the chat itself closes).
        if (! Gate::forUser($viewer)->allows('view', $group)) {
            return view('hr::chat.group-info', ['group' => null]);
        }

        $rank = [ChatParticipant::ROLE_OWNER => 0, ChatParticipant::ROLE_ADMIN => 1, ChatParticipant::ROLE_MEMBER => 2];
        $members = $group->participants
            ->whereNull('left_at')
            ->map(fn (ChatParticipant $p): array => [
                'id' => $p->user_id,
                'role' => $p->role,
                'name' => $directory->nameOf($p->user),
                'is_me' => $p->user_id === $viewer->id,
                'promoted_by' => $p->isAdmin() && $p->promoter ? $directory->nameOf($p->promoter) : null,
                'avatar' => ['type' => ChatConversation::TYPE_PRIVATE, 'other_user_id' => $p->user_id, 'avatar' => $directory->avatarOf($p->user)],
                'can' => $this->abilities($groups, $group, $p),
            ])
            ->sort(fn (array $a, array $b): int => [$rank[$a['role']] ?? 2, mb_strtolower($a['name'])] <=> [$rank[$b['role']] ?? 2, mb_strtolower($b['name'])])
            ->values();

        $member = $this->screen === 'member' ? $members->firstWhere('id', $this->memberId) : null;

        // The open member left, or is no longer this person's to change.
        if ($this->screen === 'member' && (! $member || $member['can'] === [])) {
            $this->back();
            $member = null;
        }

        return view('hr::chat.group-info', [
            'group' => $group,
            'photo' => $directory->groupPhoto($group),
            'members' => $members,
            'member' => $member,
            'mine' => $group->participantFor($viewer),
            ...($this->screen === 'add'
                ? $this->pickerData($directory, $viewer, array_values($members->map(fn (array $row): int => $row['id'])->all()))
                : []),
        ]);
    }

    /**
     * What the viewer may do to this member: 'admin', 'remove', both or none.
     *
     * @return list<string>
     */
    private function abilities(ChatGroupService $groups, ChatConversation $group, ChatParticipant $member): array
    {
        $viewer = $this->viewer();
        $mine = $group->participantFor($viewer);

        if (! $mine || $member->isOwner() || $member->user_id === $viewer->id
            || ($member->isAdmin() && ! $groups->canManageAdmin($viewer, $group, $member))) {
            return [];
        }

        return array_keys(array_filter([
            'admin' => $mine->hasRight('can_add_admins'),
            'remove' => $mine->hasRight('can_remove_members'),
        ]));
    }

    /** Run a change; a refusal is said on the panel. True when it went through. */
    private function attempt(Closure $change): bool
    {
        $this->resetErrorBag();

        try {
            $change();
        } catch (ValidationException $e) {
            $this->addError('group', collect($e->errors())->flatten()->first());

            return false;
        } catch (AuthorizationException) {
            $this->addError('group', __('hr_chat.errors.right_lost'));

            return false;
        }

        // This person's own chat, list and header catch up at once.
        $this->dispatch('chat-updated', conversationId: $this->conversationId, kind: 'group', by: $this->viewer()->id);

        return true;
    }

    private function openedMember(): User
    {
        return User::query()->whereKey($this->memberId)->firstOrFail();
    }

    private function group(): ChatConversation
    {
        return ChatConversation::query()
            ->where('type', ChatConversation::TYPE_GROUP)
            ->with(['participants.user.employee', 'participants.promoter.employee'])
            ->findOrFail($this->conversationId);
    }

    private function viewer(): User
    {
        /** @var User */
        return Auth::user();
    }
}
