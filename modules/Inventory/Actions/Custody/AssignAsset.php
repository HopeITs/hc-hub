<?php

declare(strict_types=1);

namespace Modules\Inventory\Actions\Custody;

use App\Notifications\EmployeeRecipients;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Center;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/**
 * Hands an asset in stock to an employee, a center or a department
 * (contracts §5, §6.1–§6.4, D7, D8). The custody opens, the asset becomes
 * in use and its holder columns mirror the custody; one
 * `inventory_asset.assigned` activity is logged on the asset and, for an
 * employee holder only, fans out to that employee after commit (§8).
 *
 * The holder must exist and be active; an employee or a center must be in
 * the asset's city unless the actor holds `inventory.view-all` (a department
 * has no city). A center holder is kept on the custody: the asset's
 * `center_id` is where it is registered and changes only through a transfer
 * (§6.5). `$checklistId` is stored as given (HR checklists, I09).
 * `$handedAt` is the hand-over moment when it happened before now (the
 * legacy import, I10); by default it is now.
 * `$confirmed` (the imports only) marks the custody acknowledged at this
 * moment, as AcknowledgeCustody would, so the unacknowledged-hand-over alert
 * never fires for it (I19-M2).
 */
final class AssignAsset
{
    public function __construct(private readonly EmployeeRecipients $employees) {}

    /**
     * @throws InvalidAssetState
     */
    public function handle(Asset $asset, HolderType $type, ?int $holderId, AssetCondition $conditionOut,
        ?string $notes = null, ?int $checklistId = null, ?CarbonInterface $handedAt = null, bool $confirmed = false): Custody
    {
        Gate::authorize('assign', $asset);

        /** @var User $actor */
        $actor = Auth::user();

        return DB::transaction(function () use ($asset, $type, $holderId, $conditionOut, $notes, $checklistId, $handedAt, $confirmed, $actor): Custody {
            $locked = Asset::query()->lockForUpdate()->findOrFail($asset->id);

            if ($locked->isInTransit()) {
                throw InvalidAssetState::inTransit();
            }

            if (! $locked->status->isAssignable() || Custody::query()->where('asset_id', $locked->id)->open()->lockForUpdate()->exists()) {
                throw InvalidAssetState::notAssignable();
            }

            $holderName = $this->holderName($locked, $type, $holderId, $actor);

            $custody = Custody::query()->create([
                'asset_id' => $locked->id,
                'holder_type' => $type,
                'employee_id' => $type === HolderType::Employee ? $holderId : null,
                'center_id' => $type === HolderType::Center ? $holderId : null,
                'department_id' => $type === HolderType::Department ? $holderId : null,
                'handed_by' => $actor->id,
                'handed_at' => $handedAt ?? now(),
                'condition_out' => $conditionOut,
                'notes' => self::cleanNote($notes),
                'checklist_id' => $checklistId,
                'open_marker' => Custody::OPEN,
                // The import records what is already in people's hands: confirmed at the import run (I19-M2).
                'acknowledged_at' => $confirmed ? now() : null,
                'acknowledged_by' => $confirmed ? $actor->id : null,
            ]);

            $locked->fill([
                'status' => AssetStatus::InUse,
                'holder_type' => $type,
                'employee_id' => $type === HolderType::Employee ? $holderId : null,
                'department_id' => $type === HolderType::Department ? $holderId : null,
            ])->saveAsActivity('inventory_asset.assigned', [
                'custody_id' => $custody->id,
                'employee' => $holderName,
            ], notify: $type === HolderType::Employee);

            $custody->setRelation('asset', $locked);

            return $custody;
        });
    }

    /**
     * Check the holder and return its name in both languages, for the
     * activity sentence ("handed … to :employee").
     *
     * @return array{en: string, ar: string}
     *
     * @throws InvalidAssetState
     */
    private function holderName(Asset $asset, HolderType $type, ?int $holderId, User $actor): array
    {
        if ($type === HolderType::Store) {
            throw InvalidAssetState::storeIsNotAHolder();
        }

        if ($holderId === null) {
            throw InvalidAssetState::holderUnavailable();
        }

        if ($type === HolderType::Department) {
            if (! Department::query()->whereKey($holderId)->exists()) {
                throw InvalidAssetState::holderUnavailable();
            }

            $name = Department::nameOf($holderId);

            return ['en' => $name, 'ar' => $name];
        }

        $holder = $type === HolderType::Employee
            ? Employee::query()->active()->whereKey($holderId)->first(['id', 'city_id'])
            : Center::query()->active()->whereKey($holderId)->first(['id', 'city_id', 'name_en', 'name_ar']);

        if ($holder === null) {
            throw InvalidAssetState::holderUnavailable();
        }

        $cityId = $holder->city_id === null ? null : (int) $holder->city_id;

        if ($cityId !== $asset->city_id && ! $actor->can('inventory.view-all')) {
            throw InvalidAssetState::holderOutsideCity();
        }

        if ($holder instanceof Center) {
            return ['en' => (string) $holder->name_en, 'ar' => (string) $holder->name_ar];
        }

        return $this->employees->names([$holderId])[$holderId] ?? ['en' => '', 'ar' => ''];
    }

    /**
     * A blank note is no note.
     */
    private static function cleanNote(?string $notes): ?string
    {
        $notes = trim((string) $notes);

        return $notes === '' ? null : $notes;
    }
}
