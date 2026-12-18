<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\OffboardingJourney;
use Modules\Hr\Support\Checklists\EquipmentRegister;
use Modules\Hr\Support\Journeys\OffboardingJourneys;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/*
| I09 slice 2: the exit journey's "equipment returned" step is done only when
| the checklist has nothing outstanding and the asset register says the
| employee holds nothing. The step lists what is still held. Hr reaches the
| register through the EquipmentRegister contract, so with none bound the step
| is what it was before.
*/

/**
 * The employee's open custody of a new asset in $city.
 *
 * @param  array<string, mixed>  $attributes
 */
function offEqHold(Employee $employee, City $city, array $attributes = []): Custody
{
    return Activity::withoutRecording(function () use ($employee, $city, $attributes): Custody {
        $asset = Asset::factory()->forCity($city)->inUse($employee)->create($attributes);

        return Custody::factory()->open()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id]);
    });
}

function offEqLine(Employee $employee, ?string $returnedStatus = null): Checklist
{
    return Checklist::query()->create([
        'item_id' => ChecklistItem::query()->updateOrCreate(['name' => 'Laptop'], ['order' => 1])->id,
        'employee_id' => $employee->id,
        'delivered_id' => insertHrEmployee(),
        'delivered_status' => 'delivered',
        'returned_status' => $returnedStatus,
    ]);
}

/**
 * The departure's steps keyed by step, for a journey started today.
 *
 * @return Collection<string, array<string, mixed>>
 */
function offEqSteps(Employee $employee): Collection
{
    $journey = OffboardingJourney::query()->where('employee_id', $employee->id)->first()
        ?? OffboardingJourney::query()->forceCreate(['employee_id' => $employee->id, 'contract_id' => null, 'trigger' => 'manual', 'started_at' => now()]);

    return collect(app(OffboardingJourneys::class)->steps($employee, $journey))->keyBy('key');
}

beforeEach(function () {
    $this->travelTo('2026-12-10');
    $this->city = Activity::withoutRecording(fn () => City::factory()->create());
    $this->leaver = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]));
    $this->it = Activity::withoutRecording(function (): User {
        $user = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $this->city->id])->id]);

        foreach (['inventory.view-city', 'inventory.assign'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
});

test('with an open custody the equipment step is not done, waits on HR, and names the device', function () {
    offEqHold($this->leaver, $this->city, ['asset_tag' => 'OFF-HELD-1', 'brand' => 'Dell', 'model' => 'Latitude', 'serial_number' => 'SN-OFF-1', 'purchase_price' => '999.00']);

    $step = offEqSteps($this->leaver)['equipment'];

    expect($step['state'])->toBe(OffboardingJourneys::STATE_TODO)
        ->and($step['owner'])->toBe('hr')
        ->and($step['data']['outstanding'])->toBe(0)
        ->and($step['data']['unrequested'])->toBe(0)
        ->and($step['data']['held'])->toHaveCount(1)
        ->and($step['data']['held'][0]['tag'])->toBe('OFF-HELD-1')
        ->and($step['data']['held'][0]['label'])->toContain('Dell Latitude')
        ->and(array_keys($step['data']['held'][0]))->toBe(['tag', 'label'])
        ->and(json_encode($step['data']['held']))->not->toContain('SN-OFF-1')->not->toContain('999');
});

test('the step is done after the device is returned', function () {
    $custody = offEqHold($this->leaver, $this->city, ['asset_tag' => 'OFF-HELD-2']);

    expect(offEqSteps($this->leaver)['equipment']['state'])->toBe(OffboardingJourneys::STATE_TODO);

    Activity::withoutRecording(function () use ($custody): void {
        $this->actingAs($this->it);
        app(ReturnAsset::class)->handle($custody, AssetCondition::Good);
    });

    $step = offEqSteps($this->leaver)['equipment'];

    expect($step['state'])->toBe(OffboardingJourneys::STATE_DONE)
        ->and($step['data']['held'])->toBe([]);
});

test('an asset held with no custody row also keeps the step open', function () {
    Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->inUse($this->leaver)->create(['asset_tag' => 'OFF-IMPORTED-1']));

    $step = offEqSteps($this->leaver)['equipment'];

    expect($step['state'])->toBe(OffboardingJourneys::STATE_TODO)
        ->and(array_column($step['data']['held'], 'tag'))->toBe(['OFF-IMPORTED-1']);
});

test('the journey is not complete while a device is held, and is once it is back (steps and required keys)', function () {
    $custody = offEqHold($this->leaver, $this->city);

    $steps = offEqSteps($this->leaver);
    expect(OffboardingJourneys::requiredKeys($steps->values()->all()))->toContain('equipment')
        ->and($steps['equipment']['state'])->not->toBe(OffboardingJourneys::STATE_DONE);

    // settle() needs every required step done: the equipment step is the only one this slice changes.
    $journey = OffboardingJourney::query()->where('employee_id', $this->leaver->id)->firstOrFail();
    expect(app(OffboardingJourneys::class)->settle($journey))->toBeFalse();

    Activity::withoutRecording(function () use ($custody): void {
        $this->actingAs($this->it);
        app(ReturnAsset::class)->handle($custody, AssetCondition::Good);
    });

    expect(offEqSteps($this->leaver)['equipment']['state'])->toBe(OffboardingJourneys::STATE_DONE);
});

test('checklist lines alone behave as before', function () {
    offEqLine($this->leaver);

    $step = offEqSteps($this->leaver)['equipment'];

    expect($step['state'])->toBe(OffboardingJourneys::STATE_TODO)
        ->and($step['owner'])->toBe('hr')
        ->and($step['data']['outstanding'])->toBe(1)
        ->and($step['data']['unrequested'])->toBe(1)
        ->and($step['data']['held'])->toBe([]);

    $asked = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id, 'is_active' => true]));
    offEqLine($asked, 'pending');

    $waiting = offEqSteps($asked)['equipment'];

    expect($waiting['state'])->toBe(OffboardingJourneys::STATE_WAITING)
        ->and($waiting['owner'])->toBe('receiver')
        ->and($waiting['data']['outstanding'])->toBe(1)
        ->and($waiting['data']['unrequested'])->toBe(0);
});

test('outstanding checklist lines keep the checklist state even while a device is held', function () {
    offEqLine($this->leaver, 'pending');
    offEqHold($this->leaver, $this->city, ['asset_tag' => 'OFF-BOTH-1']);

    $step = offEqSteps($this->leaver)['equipment'];

    expect($step['state'])->toBe(OffboardingJourneys::STATE_WAITING)
        ->and($step['owner'])->toBe('receiver')
        ->and($step['data']['outstanding'])->toBe(1)
        ->and(array_column($step['data']['held'], 'tag'))->toBe(['OFF-BOTH-1']);
});

test('with no register bound the step is what it was before', function () {
    offEqHold($this->leaver, $this->city);
    app()->offsetUnset(EquipmentRegister::class);

    expect(app()->bound(EquipmentRegister::class))->toBeFalse();

    $step = offEqSteps($this->leaver)['equipment'];

    expect($step['state'])->toBe(OffboardingJourneys::STATE_DONE)
        ->and($step['data'])->toBe(['outstanding' => 0, 'unrequested' => 0, 'held' => []]);
});

test('the journeys tab shows the held device under the step, and no empty checklist sentence', function () {
    offEqHold($this->leaver, $this->city, ['asset_tag' => 'OFF-TAB-1', 'brand' => 'Dell', 'model' => 'Latitude']);
    offEqSteps($this->leaver);

    Livewire::actingAs(userWithRole('Super Admin'))
        ->test('hr::employees.journeys', ['employeeId' => $this->leaver->id])
        ->assertSee(__('hr_journeys.offboarding.steps.equipment'))
        ->assertSeeHtml('data-equipment-held')
        ->assertSee('OFF-TAB-1')
        ->assertSee('Dell Latitude')
        ->assertSee(trans_choice('hr_journeys.offboarding.equipment_held', 1, ['count' => 1]))
        ->assertDontSeeHtml('data-equipment-outstanding');
});

test('the journeys tab lists the first five devices and counts the rest', function () {
    foreach (range(1, 7) as $number) {
        offEqHold($this->leaver, $this->city, ['asset_tag' => sprintf('OFF-MANY-%d', $number)]);
    }

    offEqSteps($this->leaver);

    Livewire::actingAs(userWithRole('Super Admin'))
        ->test('hr::employees.journeys', ['employeeId' => $this->leaver->id])
        ->assertSee('OFF-MANY-5')
        ->assertDontSee('OFF-MANY-6')
        ->assertSee(__('hr_journeys.offboarding.equipment_held_more', ['count' => 2]));
});

test('the journeys tab still shows the checklist sentence when lines are outstanding', function () {
    offEqLine($this->leaver);
    offEqSteps($this->leaver);

    Livewire::actingAs(userWithRole('Super Admin'))
        ->test('hr::employees.journeys', ['employeeId' => $this->leaver->id])
        ->assertSeeHtml('data-equipment-outstanding')
        ->assertDontSeeHtml('data-equipment-held');
});

test('Hr names no Inventory type', function () {
    $hits = collect(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('modules/Hr'), FilesystemIterator::SKIP_DOTS)))
        ->map(fn (SplFileInfo $file): string => $file->getPathname())
        ->filter(fn (string $path): bool => str_ends_with($path, '.php') && str_contains((string) file_get_contents($path), 'Modules\\Inventory'))
        ->values()
        ->all();

    expect($hits)->toBe([]);
});
