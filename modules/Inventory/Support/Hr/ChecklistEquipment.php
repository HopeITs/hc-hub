<?php

declare(strict_types=1);

namespace Modules\Inventory\Support\Hr;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Core\Models\User;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Checklists\EquipmentRegister;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\AssetAccess;

/**
 * Inventory's side of the HR checklist (I09, decision D2): which devices a
 * deliverer may pick for a line, handing one over with the line (an
 * AssignAsset carrying the line's id) and taking it back with the line
 * (ReturnAsset on the custody that line opened).
 *
 * What is on offer for a line: assets in stock, in the city of the line's
 * employee, inside the actor's own scope (`visibleTo`), and only for an actor
 * who holds `inventory.assign` for that city. When the line's item is named
 * like a category (its English or Arabic name, or its slug) only that
 * category is offered; otherwise every category. Never another city.
 *
 * Both writes are called inside the checklist workflow's transaction, after
 * it locked the line, so the lock order is always line, asset, custody; a
 * refusal throws a DomainException and the workflow rolls everything back.
 */
final class ChecklistEquipment implements EquipmentRegister
{
    public function __construct(private readonly AssetAccess $access, private readonly EmployeeEquipment $equipment) {}

    /**
     * {@inheritDoc}
     */
    public function offeredFor(User $actor, iterable $checklists): array
    {
        $rows = collect($checklists);

        if ($rows->isEmpty() || ! $this->access->allowsSomewhere($actor, 'inventory.assign')) {
            return [];
        }

        $cities = Employee::query()
            ->whereKey($rows->pluck('employee_id')->unique()->all())
            ->pluck('city_id', 'id');

        $allowed = [];

        foreach ($rows as $row) {
            $cityId = $cities->get($row->employee_id);

            if ($cityId !== null && $this->access->allows($actor, 'inventory.assign', (int) $cityId)) {
                $allowed[] = (int) $row->id;
            }
        }

        return $allowed;
    }

    /**
     * {@inheritDoc}
     */
    public function search(User $actor, Checklist $checklist, string $term): array
    {
        $query = $this->onOffer($actor, $checklist);

        if ($query === null) {
            return [];
        }

        $assets = $query->search($term)->orderBy('asset_tag')->limit(self::ResultLimit)->get();

        return array_values($assets->map(fn (Asset $asset): array => $this->describeAsset($asset))->all());
    }

    /**
     * {@inheritDoc}
     */
    public function describe(User $actor, Checklist $checklist, int $assetId): ?array
    {
        $asset = $this->onOffer($actor, $checklist)?->whereKey($assetId)->first();

        return $asset === null ? null : $this->describeAsset($asset);
    }

    /**
     * {@inheritDoc}
     */
    public function handOver(Checklist $checklist, int $assetId): array
    {
        $actor = Auth::user();
        $asset = $actor instanceof User ? $this->onOffer($actor, $checklist)?->whereKey($assetId)->first() : null;

        if ($asset === null) {
            throw InvalidAssetState::checklistDeviceUnavailable();
        }

        try {
            app(AssignAsset::class)->handle($asset, HolderType::Employee, (int) $checklist->employee_id, $asset->condition, null, (int) $checklist->id);
        } catch (AuthorizationException) {
            throw InvalidAssetState::checklistDeviceUnavailable();
        }

        return [
            'asset_id' => $asset->id,
            'brand' => $asset->brand,
            'model' => $asset->model,
            'serial' => $asset->serial_number,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function takeBack(Checklist $checklist): void
    {
        if ($checklist->asset_id === null) {
            return;
        }

        $custody = Custody::query()
            ->where('checklist_id', $checklist->id)
            ->where('asset_id', $checklist->asset_id)
            ->open()
            ->first();

        if ($custody === null) {
            return;
        }

        $asset = Asset::query()->find($custody->asset_id);

        if ($asset === null) {
            return;
        }

        if (Gate::denies('return', $asset)) {
            throw InvalidAssetState::takeBackNeedsInventoryRight();
        }

        try {
            app(ReturnAsset::class)->handle($custody, $asset->condition);
        } catch (AuthorizationException) {
            throw InvalidAssetState::takeBackNeedsInventoryRight();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function stillHeldBy(int $employeeId): array
    {
        return $this->equipment->stillHeld($employeeId);
    }

    /**
     * The assets that may be handed over for this line to $actor, or null
     * when nothing is on offer (no city, or no `inventory.assign` there).
     *
     * @return Builder<Asset>|null
     */
    private function onOffer(User $actor, Checklist $checklist): ?Builder
    {
        $cityId = Employee::query()->whereKey($checklist->employee_id)->value('city_id');

        if ($cityId === null || ! $this->access->allows($actor, 'inventory.assign', (int) $cityId)) {
            return null;
        }

        $query = Asset::query()
            ->visibleTo($actor)
            ->where('status', AssetStatus::InStock->value)
            ->where('city_id', (int) $cityId)
            ->with('category:id,name_en,name_ar');

        $categoryIds = $this->categoryIdsNamed($checklist);

        return $categoryIds === [] ? $query : $query->whereIn('category_id', $categoryIds);
    }

    /**
     * The categories the line's item is named after; none when it matches no
     * category (then every category is offered).
     *
     * @return list<int>
     */
    private function categoryIdsNamed(Checklist $checklist): array
    {
        $name = trim((string) ChecklistItem::query()->whereKey($checklist->item_id)->value('name'));

        if ($name === '') {
            return [];
        }

        $slug = Str::slug($name);

        $ids = Category::query()
            ->where(fn (Builder $query) => $query
                ->where('name_en', $name)
                ->orWhere('name_ar', $name)
                ->when($slug !== '', fn (Builder $query) => $query->orWhere('slug', $slug)))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values($ids);
    }

    /**
     * @return array{id: int, tag: string, label: string}
     */
    private function describeAsset(Asset $asset): array
    {
        $label = collect([
            $asset->category?->name,
            trim($asset->brand.' '.$asset->model),
            $asset->serial_number,
        ])->filter(fn (?string $part): bool => $part !== null && $part !== '')->implode(' · ');

        return ['id' => $asset->id, 'tag' => $asset->asset_tag, 'label' => $label];
    }
}
