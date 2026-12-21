<?php

namespace Modules\Hr\Livewire\Chat;

use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Component;
use Modules\Core\Models\User;
use Modules\Hr\Support\Chat\ChatDirectory;
use Modules\Hr\Support\Chat\ChatGroupService;

/**
 * A new group in two steps, as in Telegram: who is in it, then its name and
 * photo. Shown in place of the chats list, in the dock's panel and on the full
 * chat page; whichever it is opens the group (chat-group-created). The photo
 * goes up after the group exists, through ChatFileController (chat.js).
 */
class NewGroup extends Component
{
    use PicksPeople;

    public bool $naming = false;

    public string $title = '';

    public function next(): void
    {
        if ($this->picked === []) {
            $this->addError('members', __('hr_chat.errors.members_required'));

            return;
        }

        $this->resetErrorBag();
        $this->naming = true;
    }

    public function previous(): void
    {
        $this->resetErrorBag();
        $this->naming = false;
    }

    /** @return int|null the new group's id, for the photo that follows it */
    public function create(ChatGroupService $groups): ?int
    {
        $this->resetErrorBag();

        if ($this->picked === []) {
            $this->naming = false;
            $this->addError('members', __('hr_chat.errors.members_required'));

            return null;
        }

        try {
            $group = $groups->create($this->viewer(), $this->title, $this->pickedIds());
        } catch (ValidationException $e) {
            $this->addError('title', collect($e->errors())->flatten()->first());

            return null;
        }

        $this->reset('picked', 'title', 'naming', 'peopleSearch');
        $this->dispatch('chat-group-created', conversationId: $group->id);

        return $group->id;
    }

    public function render(ChatDirectory $directory): View
    {
        return view('hr::chat.new-group', $this->pickerData($directory, $this->viewer()));
    }

    private function viewer(): User
    {
        /** @var User */
        return Auth::user();
    }
}
