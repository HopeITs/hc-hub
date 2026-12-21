<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Checklists;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\DefaultDeliverable;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Journeys\OnboardingJourneys;

/**
 * The only place checklist delivery/return state may change.
 *
 * Every transition shares one shape:
 *
 *   - the row is located *through* the relationship that authorizes it
 *     (assignee for delivery, receiver for return, the edited employee for
 *     the HR workflow), so a foreign id simply does not match;
 *   - the expected source status is part of that same query, so a transition
 *     cannot skip a step or run twice;
 *   - the lookup happens inside a transaction with lockForUpdate, so two
 *     concurrent submissions serialize and the loser matches nothing;
 *   - the actor, the record and both states are written to the audit trail.
 */
final class ChecklistWorkflow
{
    public const string PENDING = 'pending';

    public const string DELIVERED = 'delivered';

    public const string RECEIVED = 'received';

    /**
     * The work inbox's batch: each item is still confirmed one by one, and
     * its audit entry carries the batch id. Null outside a batch.
     */
    private ?string $batchId = null;

    public function __construct(private readonly ChecklistNotifier $notifier) {}

    /**
     * Put an item on a deliverer's list: a pending row for this volunteer and
     * item. A row still pending moves to the new deliverer; one already
     * delivered is never touched. Returns the row only when something changed,
     * so the deliverer is told once.
     */
    public function assignForDelivery(Employee $volunteer, int $itemId, Employee $deliverer): ?Checklist
    {
        $row = DB::transaction(function () use ($volunteer, $itemId, $deliverer): ?Checklist {
            $checklist = Checklist::query()
                ->where('employee_id', $volunteer->id)
                ->where('item_id', $itemId)
                ->lockForUpdate()
                ->first();

            if ($checklist === null) {
                $checklist = Checklist::query()->create([
                    'employee_id' => $volunteer->id,
                    'item_id' => $itemId,
                    'delivered_id' => $deliverer->id,
                    'delivered_status' => self::PENDING,
                ]);

                $this->record($checklist, 'checklist_assigned', 'delivered_id', null, (string) $deliverer->id);

                return $checklist;
            }

            if ($checklist->delivered_status !== self::PENDING || (int) $checklist->delivered_id === $deliverer->id) {
                return null;
            }

            $from = $checklist->delivered_id;
            $checklist->update(['delivered_id' => $deliverer->id]);
            $this->record($checklist, 'checklist_reassigned', 'delivered_id', (string) $from, (string) $deliverer->id);

            return $checklist;
        });

        if ($row !== null) {
            $this->notifier->assigned($row, ChecklistNotifier::DELIVER);
        }

        return $row;
    }

    /**
     * The assignee confirms they handed the item over.
     */
    public function markDelivered(int $checklistId, int $actorEmployeeId, ?string $notes, ?string $batchId = null, ?int $assetId = null): Checklist
    {
        $this->batchId = $batchId;
        $register = $assetId === null ? null : $this->equipmentRegister();

        $checklist = $this->transition(
            fn (Builder $query): Builder => $query
                ->where('delivered_id', $actorEmployeeId)
                ->where('delivered_status', self::PENDING),
            $checklistId,
            [
                'delivered_status' => self::DELIVERED,
                'delivered_at' => now(),
                'notes' => $notes,
            ],
            'delivered_status',
            'checklist_delivered',
            $register === null ? null : fn (Checklist $row): array => $register->handOver($row, (int) $assetId),
        );

        // The onboarding journey reads deliveries from here: it recomputes its own
        // completion (it owns that write), once the delivery is committed.
        $employee = Employee::query()->find($checklist->employee_id);

        if ($employee !== null) {
            app(OnboardingJourneys::class)->settle($employee);
        }

        return $checklist;
    }

    /**
     * The nominated receiver confirms the item came back.
     */
    public function markReceived(int $checklistId, int $actorEmployeeId, ?string $notes, ?string $batchId = null): Checklist
    {
        $this->batchId = $batchId;
        $register = $this->equipmentRegister();

        return $this->transition(
            fn (Builder $query): Builder => $query
                ->where('receiver_id', $actorEmployeeId)
                ->where('returned_status', self::PENDING),
            $checklistId,
            [
                'returned_status' => self::RECEIVED,
                'returned_at' => now(),
                'notes' => $notes,
            ],
            'returned_status',
            'checklist_received',
            $register === null ? null : function (Checklist $row) use ($register): array {
                if ($row->asset_id !== null) {
                    $register->takeBack($row);
                }

                return [];
            },
        );
    }

    /**
     * HR starts a return cycle from the employee's record. Scoped to that
     * employee, so the checklist id cannot be swapped for another person's.
     */
    public function initiateReturn(int $checklistId, Employee $employee, int $receiverId): Checklist
    {
        return $this->transition(
            fn (Builder $query): Builder => $query
                ->where('employee_id', $employee->id)
                ->where('delivered_status', self::DELIVERED)
                // Not whereNot(): "NOT (returned_status = 'received')" is NULL
                // for a row that has never been through a return cycle.
                ->where(fn (Builder $q) => $q
                    ->whereNull('returned_status')
                    ->orWhere('returned_status', '!=', self::RECEIVED)),
            $checklistId,
            [
                'receiver_id' => $receiverId,
                'returned_status' => self::PENDING,
                'returned_at' => now(),
            ],
            'returned_status',
            'checklist_return_initiated',
        );
    }

    /**
     * The person meant to take an item back left: whoever holds their
     * position now receives it (SeatSuccession). Null when nothing changed.
     */
    public function reassignReturn(int $checklistId, Employee $receiver): ?Checklist
    {
        $row = DB::transaction(function () use ($checklistId, $receiver): ?Checklist {
            $checklist = Checklist::query()
                ->whereKey($checklistId)
                ->where('returned_status', self::PENDING)
                ->lockForUpdate()
                ->first();

            if ($checklist === null || (int) $checklist->receiver_id === $receiver->id) {
                return null;
            }

            $from = $checklist->receiver_id;
            $checklist->update(['receiver_id' => $receiver->id]);
            $this->record($checklist, 'checklist_return_reassigned', 'receiver_id', $from === null ? null : (string) $from, (string) $receiver->id);

            return $checklist;
        });

        if ($row !== null) {
            $this->notifier->assigned($row, ChecklistNotifier::RECEIVE);
        }

        return $row;
    }

    /**
     * A volunteer's contract just stopped renewing: start the return cycle
     * for whatever of their equipment is still out, and remind whoever is
     * meant to collect it. Only delivered items with no return cycle yet are
     * touched; the receiver is the governorate's default deliverer for the
     * item, and an item with none is left for HR to assign by hand.
     */
    public function requestBelongingsReturn(Employee $employee): void
    {
        $checklists = Checklist::query()
            ->where('employee_id', $employee->id)
            ->where('delivered_status', self::DELIVERED)
            ->whereNull('returned_status')
            ->get(['id', 'item_id']);

        if ($checklists->isEmpty()) {
            return;
        }

        $defaultReceivers = DefaultDeliverable::query()
            ->where('city_id', $employee->city_id)
            ->pluck('employee_id', 'item_id');

        foreach ($checklists as $checklist) {
            $receiverId = $defaultReceivers->get($checklist->item_id);

            if (! $receiverId) {
                continue;
            }

            $updated = $this->initiateReturn($checklist->id, $employee, (int) $receiverId);

            $this->notifier->assigned($updated, ChecklistNotifier::RECEIVE);
        }
    }

    /**
     * HR closes a completed cycle, removing the assignment record.
     */
    public function finalizeReturn(int $checklistId, Employee $employee): void
    {
        DB::transaction(function () use ($checklistId, $employee): void {
            $checklist = Checklist::query()
                ->whereKey($checklistId)
                ->where('employee_id', $employee->id)
                ->where('returned_status', self::RECEIVED)
                ->lockForUpdate()
                ->first();

            abort_unless($checklist !== null, Response::HTTP_NOT_FOUND);

            $this->record($checklist, 'checklist_finalized', 'returned_status', self::RECEIVED, null);

            $checklist->delete();
        });
    }

    /**
     * @param  callable(Builder<Checklist>): Builder<Checklist>  $scope  the authorization + expected-state filter
     * @param  array<string, mixed>  $attributes
     * @param  (callable(Checklist): array<string, mixed>)|null  $withLockedRow  runs on the locked row, inside the
     *                                                                           transaction, and returns more attributes to write; whatever it throws rolls the
     *                                                                           whole transition back
     */
    private function transition(callable $scope, int $checklistId, array $attributes, string $stateColumn, string $event, ?callable $withLockedRow = null): Checklist
    {
        return DB::transaction(function () use ($scope, $checklistId, $attributes, $stateColumn, $event, $withLockedRow): Checklist {
            $checklist = $scope(Checklist::query()->whereKey($checklistId))
                ->lockForUpdate()
                ->first();

            // Deliberately the same answer as "no such checklist": a caller
            // probing ids learns nothing about records they cannot act on.
            abort_unless($checklist !== null, Response::HTTP_NOT_FOUND);

            $from = $checklist->getAttribute($stateColumn);

            $checklist->update($attributes + ($withLockedRow === null ? [] : $withLockedRow($checklist)));

            $this->record($checklist, $event, $stateColumn, $from, $checklist->getAttribute($stateColumn));

            return $checklist;
        });
    }

    /**
     * The equipment register, when a module offers one.
     */
    private function equipmentRegister(): ?EquipmentRegister
    {
        return app()->bound(EquipmentRegister::class) ? app(EquipmentRegister::class) : null;
    }

    /**
     * The audit entry of one transition.
     *
     * STUB: the old app wrote this to the `checklist` activity log. The hub's
     * activity recorder needs a morph key for Checklist in
     * AppServiceProvider::configureMorphMap() (a shared file), so until that
     * is added the entry goes to the application log.
     */
    private function record(Checklist $checklist, string $event, string $column, ?string $from, ?string $to): void
    {
        Log::info('hr.checklist.'.$event, [
            'checklist_id' => $checklist->id,
            'actor_user_id' => Auth::id(),
            'transition' => $column,
            'from' => $from,
            'to' => $to,
            'employee_id' => $checklist->employee_id,
            'item_id' => $checklist->item_id,
        ] + ($this->batchId !== null ? ['batch_id' => $this->batchId] : []));

        $this->batchId = null;
    }
}
