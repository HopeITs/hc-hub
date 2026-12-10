<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Journeys;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\DefaultDeliverable;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Checklists\ChecklistPeople;

/**
 * What the delivery list (Checklist / DefaultDeliverable) says about a new
 * volunteer, read for the onboarding journey. Nothing is copied or stored: a
 * group of items is done when every item of that group is delivered to them
 * (checklists.delivered_status = delivered). ChecklistWorkflow stays the only
 * writer of those rows.
 *
 * Groups (ChecklistItem::onboarding_group): electronics and card are steps of
 * the journey, "other" items count for completion without a deadline, the Mug
 * (after_probation) is outside the journey, and "exit" items are returns.
 *
 * Which electronics: the ones asked for this person, kept on their journey
 * (electronics_item_ids): their position's list (Position::onboarding_electronics)
 * unless HR changed it at the hire. Null asks for every item, as before.
 *
 * Who delivers an electronics item: the person HR picked for this volunteer
 * (OnboardingJourneys::chooseElectronicsDeliverer), else whoever the city's
 * delivery list names for that item, else the city's only IT person. With
 * nobody the item waits for HR. Every other group uses the city's default deliverers
 * (DefaultDeliverable), and the items of those groups are the ones the city
 * names there.
 */
class OnboardingDeliveries
{
    public const string IT_DEPARTMENT_CODE = 'IT';

    /**
     * @return array{configured: bool, complete: bool, items: Collection<int, array{id: int, name: string, delivered: bool, deliverer: ?Employee}>, missing: Collection<int, array{id: int, name: string, delivered: bool, deliverer: ?Employee}>}
     */
    public function group(Employee $employee, string $group): array
    {
        $electronics = $group === ChecklistItem::GROUP_ELECTRONICS;

        $entries = $electronics
            ? $this->electronicsEntries($employee)
            : $this->defaultEntries($employee, $group);

        $delivered = $entries->isEmpty()
            ? collect()
            : Checklist::query()
                ->where('employee_id', $employee->id)
                ->whereIn('item_id', $entries->pluck('id'))
                ->where('delivered_status', 'delivered')
                ->pluck('item_id')
                ->flip();

        $items = $entries->map(fn (array $entry): array => $this->withDelivered($entry, $delivered->has($entry['id'])))->values();
        $missing = $items->where('delivered', false)->values();

        // Nothing asked for this person on purpose (their position needs no
        // electronics, or HR unticked every item): nothing to wait for.
        $noneNeeded = $electronics && $employee->onboardingJourney?->electronics_item_ids === [];

        return [
            'configured' => $noneNeeded || $items->isNotEmpty(),
            'complete' => $noneNeeded || ($items->isNotEmpty() && $missing->isEmpty()),
            'items' => $items,
            'missing' => $missing,
        ];
    }

    /**
     * IT of the volunteer's city: active people with a running contract on a
     * position of the IT department, in the same city, never the volunteer.
     *
     * @return Collection<int, Employee>
     */
    public function itStaff(Employee $volunteer): Collection
    {
        if ($volunteer->city_id === null) {
            return collect();
        }

        return Employee::query()
            ->where('is_active', true)
            ->where('city_id', $volunteer->city_id)
            ->whereKeyNot($volunteer->id)
            ->whereHas('contracts', fn ($contract) => $contract
                ->activeNow()
                ->whereHas('position.department', fn ($department) => $department->where('code', self::IT_DEPARTMENT_CODE)))
            ->with('account')
            ->orderBy('id')
            ->get();
    }

    /**
     * People HR may pick to hand the electronics over: IT of the volunteer's
     * city, plus whoever the city's delivery list names for electronics.
     *
     * @return Collection<int, Employee>
     */
    public function electronicsCandidates(Employee $volunteer): Collection
    {
        $named = $volunteer->city_id === null
            ? collect()
            : DefaultDeliverable::query()
                ->where('city_id', $volunteer->city_id)
                ->whereHas('item', fn ($item) => $item->where('onboarding_group', ChecklistItem::GROUP_ELECTRONICS))
                ->with('employee.account')
                ->get()
                ->pluck('employee')
                ->filter(fn (?Employee $employee): bool => $employee !== null && $employee->is_active && $employee->id !== $volunteer->id);

        return $this->itStaff($volunteer)->concat($named)->unique('id')->sortBy('id')->values();
    }

    /**
     * The single person handing every electronics item over, or null when it
     * is several people (the city names different ones per item) or nobody.
     */
    public function electronicsDeliverer(Employee $volunteer): ?Employee
    {
        $people = $this->group($volunteer, ChecklistItem::GROUP_ELECTRONICS)['items']
            ->pluck('deliverer')
            ->filter()
            ->unique('id');

        return $people->count() === 1 ? $people->first() : null;
    }

    /**
     * Whether a person may open the hand-over page: the service departments
     * (IT, CT, HR) by position, the same rule as the menu link, anyone the
     * delivery list names, anyone with something waiting for them. The rows
     * themselves are scoped to the person (ChecklistWorkflow), so this only
     * decides who sees the page, not what they can touch.
     */
    public function mayHandOut(int $employeeId): bool
    {
        return Employee::query()
            ->whereKey($employeeId)
            ->whereHas('contracts', fn ($contract) => $contract
                ->activeNow()
                ->whereHas('position.department', fn ($department) => $department->whereIn('code', ChecklistPeople::SERVICE_DEPARTMENT_CODES)))
            ->exists()
            || DefaultDeliverable::query()->where('employee_id', $employeeId)->exists()
            || Checklist::query()->where('delivered_id', $employeeId)->where('delivered_status', 'pending')->exists();
    }

    /**
     * The deliverers (with their login accounts) of the items still missing in a group.
     *
     * @return Collection<int, Employee>
     */
    public function deliverersOfMissing(Employee $employee, string $group): Collection
    {
        return $this->group($employee, $group)['missing']
            ->pluck('deliverer')
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * The Mug: due once the volunteer has a real contract that is not a trial
     * (after a trial, or from their first contract when they never had one),
     * delivered by whoever the city names for it. Not a step of the journey.
     *
     * @return array{due: bool, configured: bool, delivered: bool, items: Collection<int, array{id: int, name: string, delivered: bool, deliverer: ?Employee}>}
     */
    public function mug(Employee $employee): array
    {
        $group = $this->group($employee, ChecklistItem::GROUP_AFTER_PROBATION);

        return [
            'due' => $this->hasStartedNonTrialContract($employee),
            'configured' => $group['configured'],
            'delivered' => $group['complete'],
            'items' => $group['items'],
        ];
    }

    public function hasStartedNonTrialContract(Employee $employee): bool
    {
        $today = now(config('app.timezone'))->startOfDay();

        return $employee->realContracts()
            ->where('is_active', true)
            ->whereDate('start_date', '<=', $today->toDateString())
            ->get()
            ->contains(fn ($contract): bool => ! $contract->isTrial());
    }

    /**
     * Every electronics item of the delivery list, in order.
     *
     * @return Collection<int, ChecklistItem>
     */
    public function electronicsItems(): Collection
    {
        return ChecklistItem::query()->where('onboarding_group', ChecklistItem::GROUP_ELECTRONICS)->orderBy('id')->get();
    }

    /**
     * What to store for a chosen set of electronics: only real electronics
     * items, and null when that is all of them, so an item added to the list
     * later is asked for too.
     *
     * @param  array<int, mixed>|null  $ids
     * @return list<int>|null
     */
    public function electronicsSelection(?array $ids): ?array
    {
        $all = array_map(fn ($id): int => (int) $id, $this->electronicsItems()->pluck('id')->all());
        $kept = $this->keepElectronics($ids);

        return $ids === null || array_diff($all, $kept) === [] ? null : $kept;
    }

    /**
     * The ids of the electronics a position's holders are asked for: the
     * position's own list, or every item when it names none (null).
     *
     * @return list<int>
     */
    public function electronicsFor(?Position $position): array
    {
        return $this->keepElectronics($position?->onboarding_electronics);
    }

    /**
     * @param  array<int, mixed>|null  $ids  null = every item
     * @return list<int>
     */
    private function keepElectronics(?array $ids): array
    {
        $all = array_map(fn ($id): int => (int) $id, $this->electronicsItems()->pluck('id')->all());

        if ($ids === null) {
            return array_values($all);
        }

        $wanted = array_map('intval', $ids);

        return array_values(array_filter($all, fn (int $id): bool => in_array($id, $wanted, true)));
    }

    /**
     * @param  array{id: int, name: string, deliverer: ?Employee}  $entry
     * @return array{id: int, name: string, delivered: bool, deliverer: ?Employee}
     */
    private function withDelivered(array $entry, bool $delivered): array
    {
        return ['id' => $entry['id'], 'name' => $entry['name'], 'delivered' => $delivered, 'deliverer' => $entry['deliverer']];
    }

    /**
     * What the volunteer's city's delivery list names for these items, by item.
     *
     * @param  Collection<int, ChecklistItem>  $items
     * @return Collection<int|string, EloquentCollection<int, DefaultDeliverable>>
     */
    private function defaultsByItem(Employee $volunteer, Collection $items): Collection
    {
        if ($volunteer->city_id === null || $items->isEmpty()) {
            return new Collection;
        }

        return DefaultDeliverable::query()
            ->where('city_id', $volunteer->city_id)
            ->whereIn('item_id', $items->pluck('id'))
            ->with('employee.account')
            ->orderBy('id')
            ->get()
            ->groupBy('item_id');
    }

    /** @return Collection<int, array{id: int, name: string, deliverer: ?Employee}> */
    private function electronicsEntries(Employee $volunteer): Collection
    {
        // Only what was asked for this person (their position's list, or HR's
        // choice at the hire); a journey started before that rule asks for all.
        $chosenItems = $volunteer->onboardingJourney?->electronics_item_ids;
        $items = $this->electronicsItems()
            ->when($chosenItems !== null, fn (Collection $items) => $items->whereIn('id', array_map('intval', $chosenItems))->values());

        $defaults = $this->defaultsByItem($volunteer, $items);

        $staff = $this->itStaff($volunteer);
        $chosenId = $volunteer->onboardingJourney?->electronics_deliverer_id;
        $chosen = $chosenId !== null ? $this->electronicsCandidates($volunteer)->first(fn (Employee $candidate): bool => (int) $candidate->id === (int) $chosenId) : null;
        $only = $staff->count() === 1 ? $staff->first() : null;

        return $items->map(function (ChecklistItem $item) use ($defaults, $chosen, $only, $volunteer): array {
            $named = $defaults->get($item->id)?->map(fn (DefaultDeliverable $deliverable): ?Employee => $deliverable->employee)
                ->first(fn (?Employee $employee): bool => $employee !== null && $employee->is_active && $employee->id !== $volunteer->id);

            return ['id' => (int) $item->id, 'name' => (string) $item->name, 'deliverer' => $chosen ?? $named ?? $only];
        })->values();
    }

    /** @return Collection<int, array{id: int, name: string, deliverer: ?Employee}> */
    private function defaultEntries(Employee $employee, string $group): Collection
    {
        if ($employee->city_id === null) {
            return collect();
        }

        return DefaultDeliverable::query()
            ->where('city_id', $employee->city_id)
            ->whereHas('item', fn ($item) => $item->where('onboarding_group', $group))
            ->with(['item', 'employee.account'])
            ->orderBy('item_id')
            ->get()
            ->groupBy('item_id')
            ->map(fn (EloquentCollection $perItem): array => $this->defaultEntry($perItem))
            ->values();
    }

    /**
     * @param  EloquentCollection<int, DefaultDeliverable>  $perItem  the people the city's list names for one item
     * @return array{id: int, name: string, deliverer: ?Employee}
     */
    private function defaultEntry(EloquentCollection $perItem): array
    {
        $first = $perItem->first();

        return [
            'id' => (int) $first->item_id,
            'name' => (string) $first->item->name,
            'deliverer' => $first->employee,
        ];
    }
}
