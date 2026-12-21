<?php

use App\Models\Activity;
use App\Models\Permission;
use App\Support\Modules\ModuleRegistry;
use App\Support\Timeline\EmployeeTimeline;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Timeline\EquipmentTimelineSource;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\Timeline\CustodyTimelineSource;

require_once __DIR__.'/HubHelpers.php';

/*
| I17: what an employee was handed and gave back, on their timeline. The
| entries come from the custody table through EmployeeEquipment, so a
| city-scoped viewer never reads an asset outside their scope, and a custody
| that came from an HR checklist is left to Hr's own Equipment source so one
| hand-over is never listed twice.
*/

/**
 * One custody of $employee: handed $handedDaysAgo days ago and, when given, returned $returnedDaysAgo days ago.
 *
 * @param  array<string, mixed>  $custody
 */
function hubCustody(Employee $employee, City $city, int $handedDaysAgo, ?int $returnedDaysAgo = null, array $custody = [], array $asset = []): Custody
{
    return Activity::withoutRecording(function () use ($employee, $city, $handedDaysAgo, $returnedDaysAgo, $custody, $asset): Custody {
        $handedAt = now()->subDays($handedDaysAgo)->startOfHour();
        $asset = Asset::factory()->forCity($city)->inStock()->create($asset + ['brand' => 'Dell', 'model' => 'Latitude']);

        if ($returnedDaysAgo === null) {
            $asset->forceFill(['status' => 'in_use', 'holder_type' => 'employee', 'employee_id' => $employee->id])->save();
        }

        $factory = Custody::factory();
        $factory = $returnedDaysAgo === null ? $factory->open() : $factory->returned();

        return $factory->create($custody + [
            'asset_id' => $asset->id,
            'employee_id' => $employee->id,
            'handed_at' => $handedAt,
            ...($returnedDaysAgo === null ? [] : ['returned_at' => now()->subDays($returnedDaysAgo)->startOfHour()]),
        ]);
    });
}

/**
 * The module's entries for one employee as a viewer reads them.
 *
 * @return list<array{date: CarbonImmutable|null, title: string, detail: string|null, href: string|null}>
 */
function hubTimelineEntries(User $viewer, int $employeeId): array
{
    return app(CustodyTimelineSource::class)->entries($viewer, $employeeId);
}

beforeEach(function () {
    $this->city = City::factory()->create();
    $this->away = City::factory()->create();
    $this->employee = Employee::factory()->create(['city_id' => $this->city->id]);
});

test('the module registers its timeline source with an icon of its own', function () {
    $sources = array_map(get_class(...), app(ModuleRegistry::class)->timelineSources());
    $source = app(CustodyTimelineSource::class);

    expect($sources)->toContain(CustodyTimelineSource::class)
        ->and($source->key())->toBe('asset-custody')
        ->and($source->icon())->not->toBe(app(EquipmentTimelineSource::class)->icon())
        ->and($source->label())->not->toStartWith('inventory.hub');
});

test('a hand-over and a return are one entry each, dated, naming the device', function () {
    $returned = hubCustody($this->employee, $this->city, 10, 5);
    $open = hubCustody($this->employee, $this->city, 2);
    $viewer = hubUser($this->city, ['inventory.view-city']);

    $entries = hubTimelineEntries($viewer, $this->employee->id);
    $byTitle = collect($entries)->groupBy('title');

    expect($entries)->toHaveCount(3)
        ->and($byTitle->keys()->all())->toEqualCanonicalizing([__('inventory.hub.timeline.received'), __('inventory.hub.timeline.returned')])
        ->and($byTitle[__('inventory.hub.timeline.received')])->toHaveCount(2)
        ->and($byTitle[__('inventory.hub.timeline.returned')])->toHaveCount(1)
        ->and($byTitle[__('inventory.hub.timeline.returned')][0]['date']->getTimestamp())->toBe($returned->returned_at->getTimestamp())
        ->and(collect($entries)->pluck('date')->contains(fn ($date): bool => $date->getTimestamp() === $open->handed_at->getTimestamp()))->toBeTrue()
        ->and($entries[0]['detail'])->toContain('Dell');

    $details = collect($entries)->pluck('detail')->implode(' | ');
    $tags = Asset::query()->whereIn('id', [$returned->asset_id, $open->asset_id])->pluck('asset_tag');
    expect($details)->toContain($tags[0])->toContain($tags[1]);
});

test('the entries show on the employee timeline beside Hr\'s own sources', function () {
    hubCustody($this->employee, $this->city, 4);
    $viewer = hubUser($this->city, ['inventory.view-city']);

    $entries = app(EmployeeTimeline::class)->entries($viewer, $this->employee->id);

    expect(collect($entries)->pluck('source')->all())->toContain('asset-custody');
});

test('who sees the entries: the employee, view-all, or view-city in the employee city', function () {
    hubCustody($this->employee, $this->city, 3);
    $source = app(CustodyTimelineSource::class);
    $self = hubUser($this->city, [], $this->employee);
    $sameCity = hubUser($this->city, ['inventory.view-city']);
    $otherCity = hubUser($this->away, ['inventory.view-city']);
    $everywhere = hubUser($this->away, ['inventory.view-all']);
    $nobody = hubUser($this->city, []);

    expect($source->allows($self, $this->employee->id))->toBeTrue()
        ->and($source->allows($sameCity, $this->employee->id))->toBeTrue()
        ->and($source->allows($everywhere, $this->employee->id))->toBeTrue()
        ->and($source->allows($otherCity, $this->employee->id))->toBeFalse()
        ->and($source->allows($nobody, $this->employee->id))->toBeFalse()
        ->and($source->allows($sameCity, 999999))->toBeFalse();
});

test('a city-scoped viewer never reads an asset outside their scope', function () {
    $inside = hubCustody($this->employee, $this->city, 6, 4);
    $outside = hubCustody($this->employee, $this->away, 9, 8);
    $viewer = hubUser($this->city, ['inventory.view-city']);
    $everywhere = hubUser($this->city, ['inventory.view-all']);
    $self = hubUser($this->city, [], $this->employee);
    $tagOf = fn (Custody $custody): string => (string) Asset::query()->whereKey($custody->asset_id)->value('asset_tag');

    $seen = collect(hubTimelineEntries($viewer, $this->employee->id))->pluck('detail')->implode('|');
    $all = collect(hubTimelineEntries($everywhere, $this->employee->id))->pluck('detail')->implode('|');
    $own = collect(hubTimelineEntries($self, $this->employee->id))->pluck('detail')->implode('|');

    expect($seen)->toContain($tagOf($inside))->not->toContain($tagOf($outside))
        ->and($all)->toContain($tagOf($inside))->toContain($tagOf($outside))
        ->and($own)->toContain($tagOf($inside))->toContain($tagOf($outside));
});

test('the link opens the asset page only when the viewer may open it', function () {
    $open = hubCustody($this->employee, $this->city, 2);
    $operator = hubUser($this->city, ['inventory.view-city']);
    $self = hubUser($this->city, [], $this->employee);

    expect(hubTimelineEntries($operator, $this->employee->id)[0]['href'])->toBe(route('inventory.assets.show', $open->asset_id))
        ->and(hubTimelineEntries($self, $this->employee->id)[0]['href'])->toBeNull();

    // Holding the view-own right, the employee may open what they hold now, but not what they gave back.
    $self->givePermissionTo(Permission::findOrCreate('inventory.view-own', 'web'));
    $holderOnly = $self->fresh();

    expect(hubTimelineEntries($holderOnly, $this->employee->id)[0]['href'])->toBe(route('inventory.assets.show', $open->asset_id));

    $past = hubCustody($this->employee, $this->city, 12, 11);
    $entries = collect(hubTimelineEntries($holderOnly, $this->employee->id));
    $returnedEntry = $entries->first(fn (array $entry): bool => $entry['title'] === __('inventory.hub.timeline.returned'));

    expect($past->asset_id)->toBeInt()->and($returnedEntry['href'])->toBeNull();
});

test('a custody that came from an HR checklist is not listed again', function () {
    $itemId = DB::table('checklist_items')->insertGetId(['name' => 'Laptop', 'order' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $checklistId = DB::table('checklists')->insertGetId([
        'item_id' => $itemId, 'employee_id' => $this->employee->id, 'delivered_id' => $this->employee->id, 'brand' => 'Dell',
        'delivered_at' => now()->subDays(5), 'returned_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    hubCustody($this->employee, $this->city, 5, 1, ['checklist_id' => $checklistId]);
    $direct = hubCustody($this->employee, $this->city, 3);
    $viewer = hubUser($this->city, ['inventory.view-city']);

    $mine = hubTimelineEntries($viewer, $this->employee->id);
    $hr = app(EquipmentTimelineSource::class)->entries($viewer, $this->employee->id);

    expect($mine)->toHaveCount(1)
        ->and($mine[0]['title'])->toBe(__('inventory.hub.timeline.received'))
        ->and($mine[0]['href'])->toBe(route('inventory.assets.show', $direct->asset_id))
        ->and($hr)->toHaveCount(2);
});
