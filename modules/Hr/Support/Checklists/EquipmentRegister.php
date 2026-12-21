<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Checklists;

use DomainException;
use Modules\Core\Models\User;
use Modules\Hr\Models\Checklist;

/**
 * What the checklist workflow asks of an equipment register (I09): which
 * device a deliverer may pick for a line, handing it over with the line, and
 * taking it back with the line. Hr names no Inventory type: the Inventory
 * module binds an implementation in its service provider, and with none bound
 * every line behaves as it did before devices existed.
 *
 * Resolve it with `app()->bound(EquipmentRegister::class) ? app(EquipmentRegister::class) : null`.
 */
interface EquipmentRegister
{
    /**
     * The most devices one search returns.
     */
    public const int ResultLimit = 20;

    /**
     * The ids of the lines, among $checklists, for which $actor may pick a
     * device. A permission and city check: it costs a constant number of
     * queries however many lines are given.
     *
     * @param  iterable<Checklist>  $checklists
     * @return list<int>
     */
    public function offeredFor(User $actor, iterable $checklists): array;

    /**
     * At most 20 devices on offer for the line whose tag, serial, brand or
     * model contain $term (a blank term lists the first ones). Nothing when
     * the line is not on offer to $actor.
     *
     * @return list<array{id: int, tag: string, label: string}>
     */
    public function search(User $actor, Checklist $checklist, string $term): array;

    /**
     * One device as the picker shows it, or null when it is not on offer for
     * this line to $actor.
     *
     * @return array{id: int, tag: string, label: string}|null
     */
    public function describe(User $actor, Checklist $checklist, int $assetId): ?array;

    /**
     * Hand device $assetId over to the line's employee, as the signed-in user,
     * inside the caller's transaction. Returns what the line records.
     *
     * @return array{asset_id: int, brand: string|null, model: string|null, serial: string|null}
     *
     * @throws DomainException with a translated message when the register refuses
     */
    public function handOver(Checklist $checklist, int $assetId): array;

    /**
     * Take back the device handed over with the line, if it is still out,
     * inside the caller's transaction.
     *
     * @throws DomainException with a translated message when the register refuses
     */
    public function takeBack(Checklist $checklist): void;

    /**
     * What the register says the employee still holds: one entry per device,
     * the tag and a short label (category, brand, model), ordered by tag.
     * Empty when nothing. Not filtered by who asks: HR must know what to chase.
     *
     * @return list<array{tag: string, label: string}>
     */
    public function stillHeldBy(int $employeeId): array;
}
