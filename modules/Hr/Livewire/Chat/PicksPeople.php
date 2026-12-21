<?php

namespace Modules\Hr\Livewire\Chat;

use Illuminate\Support\Collection;
use Modules\Core\Models\User;
use Modules\Hr\Support\Chat\ChatDirectory;

/**
 * Choosing colleagues for a group (a new one, or more members): a search and
 * the people ticked so far, who stay ticked while the search changes. The ids
 * come from the browser; ChatGroupService adds only active people.
 */
trait PicksPeople
{
    public string $peopleSearch = '';

    /** @var list<int> user ids, in the order they were ticked */
    public array $picked = [];

    public function togglePerson(int $userId): void
    {
        $this->resetErrorBag();
        $this->picked = in_array($userId, $this->picked, true)
            ? array_values(array_diff($this->picked, [$userId]))
            : [...$this->picked, $userId];
        // Found and ticked: the next name is typed into an empty box.
        $this->peopleSearch = '';
    }

    /** @return list<int> */
    protected function pickedIds(): array
    {
        return array_map(intval(...), $this->picked);
    }

    /**
     * What chat/partials/people-picker needs.
     *
     * @param  list<int>  $exceptUserIds  people not offered (already members)
     * @return array{people: Collection<int, array{id: int, name: string, avatar: string}>, pickedPeople: Collection<int, array{id: int, name: string, avatar: string}>}
     */
    protected function pickerData(ChatDirectory $directory, User $viewer, array $exceptUserIds = []): array
    {
        return [
            'people' => $directory->people($viewer, $this->peopleSearch, 50, $exceptUserIds),
            'pickedPeople' => $directory->picked($this->pickedIds()),
        ];
    }
}
