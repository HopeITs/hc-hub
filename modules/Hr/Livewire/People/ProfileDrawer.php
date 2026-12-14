<?php

declare(strict_types=1);

namespace Modules\Hr\Livewire\People;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;

/**
 * The person card (hc-hr's position.profile-drawer): a side drawer with a
 * colleague's photo, position, placement, work contact, a "Message" button,
 * their manager and their direct reports. Any element with
 * data-open-profile="{employee id}", or the browser event 'open-profile',
 * opens it.
 *
 * Everything in it is directory information. Who may appear at all is
 * EmployeePolicy::viewDirectory (former employees stay hidden from staff).
 * openProfile() takes any id the browser sends, so unknown and hidden ids get
 * the same 404, and the check runs again on every later request.
 */
class ProfileDrawer extends Component
{
    #[Locked]
    public ?int $employeeId = null;

    /** Set when this request closed a drawer the viewer may no longer see. */
    protected bool $dropped = false;

    public function hydrate(): void
    {
        if ($this->employeeId !== null && $this->visibleEmployee($this->employeeId) === null) {
            $this->employeeId = null;
            $this->dropped = true;
        }
    }

    public function openProfile(mixed $employeeId = null): void
    {
        $employee = $this->visibleEmployee($employeeId);

        if ($employee === null) {
            $this->employeeId = null;

            abort(404);
        }

        $this->employeeId = (int) $employee->id;
        $this->dropped = false;
    }

    public function render(): View
    {
        if ($this->dropped) {
            $this->dispatch('profile-unavailable');
        }

        $employee = $this->employeeId === null ? null : $this->visibleEmployee($this->employeeId);
        $position = $employee === null ? null : $this->positionOf($employee);
        $manager = $position?->directManager === null ? null : $this->holderOf($position->directManager);

        return view('hr::people.profile-drawer', [
            'employee' => $employee,
            'position' => $position,
            'manager' => $manager,
            'reports' => $position === null ? collect() : $this->reportsOf($position),
        ]);
    }

    private function positionOf(Employee $employee): ?Position
    {
        $positionId = Contract::query()->activeNow()->where('employee_id', $employee->id)->latest()->value('position_id');

        return $positionId === null ? null : Position::query()
            ->with(['department', 'center', 'program', 'city', 'directManager'])
            ->find($positionId);
    }

    /**
     * The first current holder of a position, or null when it is vacant.
     */
    private function holderOf(Position $position): ?Employee
    {
        $employeeId = Contract::query()->activeNow()->where('position_id', $position->id)->orderBy('id')->value('employee_id');

        return $employeeId === null ? null : Employee::query()->where('is_active', true)->find($employeeId);
    }

    /**
     * The positions reporting to this one, each with its active holders.
     *
     * @return Collection<int, array{position: Position, holders: Collection<int, Employee>}>
     */
    private function reportsOf(Position $position): Collection
    {
        $positions = Position::query()->where('direct_manager_id', $position->id)->where('is_active', true)->get();
        $holders = Contract::query()->activeNow()->whereIn('position_id', $positions->pluck('id'))
            ->with('employee')->get()
            ->filter(fn (Contract $contract): bool => (bool) $contract->employee?->is_active)
            ->groupBy('position_id');

        return $positions->map(fn (Position $report): array => [
            'position' => $report,
            'holders' => ($holders[$report->id] ?? collect())->pluck('employee')->unique('id')->values(),
        ]);
    }

    private function visibleEmployee(mixed $employeeId): ?Employee
    {
        $user = auth()->user();

        if ($user === null || ! (is_int($employeeId) || (is_string($employeeId) && ctype_digit($employeeId)))) {
            return null;
        }

        $employee = Employee::query()->with(['account:id,employee_id,email', 'city'])->find((int) $employeeId);

        return $employee !== null && Gate::forUser($user)->allows('viewDirectory', $employee) ? $employee : null;
    }
}
