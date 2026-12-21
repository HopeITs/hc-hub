<?php

use App\Models\Activity;
use App\Models\Permission;
use Database\Seeders\Inventory\InventoryCategorySeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\EmployeeItem;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/*
| inventory:migrate-employee-items (I11): HR's employee_items rows become
| assets with an open custody on the employee, through CreateAsset /
| AssignAsset, dated by the row's created_at. The data is invented. A second
| run changes nothing; a dry run writes nothing; the console and the report
| file hold row ids, columns and reasons, never a name, a serial or a note.
*/

/**
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function employeeItemsRun(array $options = []): array
{
    $code = Artisan::call('inventory:migrate-employee-items', $options);

    return [$code, Artisan::output()];
}

/**
 * @param  array<string, mixed>  $attributes
 */
function employeeItem(Employee $employee, array $attributes = [], string $createdAt = '2024-03-05 10:00:00'): EmployeeItem
{
    return Activity::withoutRecording(function () use ($employee, $attributes, $createdAt): EmployeeItem {
        $item = new EmployeeItem(['employee_id' => $employee->id, 'item' => 'Laptop', 'status' => 'In Use', ...$attributes]);
        $item->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();

        return $item;
    });
}

/**
 * @return array<string, int>
 */
function employeeItemsCounts(): array
{
    return [
        'assets' => DB::table('inventory_assets')->count(),
        'custodies' => DB::table('inventory_custodies')->count(),
        'activities' => DB::table('activities')->count(),
        'items' => DB::table('employee_items')->count(),
    ];
}

beforeEach(function () {
    $this->seed(InventoryCategorySeeder::class);

    Activity::withoutRecording(function (): void {
        $this->city = City::factory()->create(['name_en' => 'Aleppo', 'slug' => 'ALP']);
        $this->employee = Employee::factory()->create([
            'first_name_en' => 'Zed', 'last_name_en' => 'Holderson', 'city_id' => $this->city->id,
        ]);
        $this->other = Employee::factory()->create(['first_name_en' => 'Yan', 'last_name_en' => 'Otherman', 'city_id' => $this->city->id]);
        $this->actor = User::factory()->create();

        foreach (['inventory.import', 'inventory.manage', 'inventory.assign', 'inventory.view-all'] as $permission) {
            $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $this->actor = $this->actor->fresh();
    });
});

test('a row without an asset creates one in the employee city and opens a custody dated by the row', function () {
    employeeItem($this->employee, ['brand' => 'Acme', 'model' => 'X1', 'serial_number' => ' qq-1001 ', 'notes' => 'has a sticker']);

    [$code, $output] = employeeItemsRun(['--as' => $this->actor->email]);

    $asset = Asset::query()->where('legacy_source', 'employee_items')->firstOrFail();
    $custody = $asset->openCustody;

    expect($code)->toBe(0)
        ->and($output)->not->toContain('Dry run')
        ->and(Asset::query()->count())->toBe(1)
        ->and($asset->serial_number)->toBe('QQ-1001')
        ->and($asset->category->slug)->toBe('laptop')
        ->and([$asset->brand, $asset->model, $asset->notes])->toBe(['Acme', 'X1', 'has a sticker'])
        ->and($asset->city_id)->toBe($this->city->id)
        ->and($asset->status)->toBe(AssetStatus::InUse)
        ->and($asset->employee_id)->toBe($this->employee->id)
        ->and($custody->holder_type)->toBe(HolderType::Employee)
        ->and($custody->employee_id)->toBe($this->employee->id)
        ->and($custody->handed_at->format('Y-m-d H:i:s'))->toBe('2024-03-05 10:00:00')
        ->and($custody->acknowledged_at)->not->toBeNull()   // I19-M2: confirmed at the import run
        ->and($custody->acknowledged_by)->toBe($this->actor->id)
        ->and(EmployeeItem::query()->count())->toBe(1);
});

test('an asset with the same serial is matched, not duplicated, and handed to the employee', function () {
    $asset = Asset::factory()->inStock()->forCity($this->city)->create(['serial_number' => 'SN-MATCH-1']);
    employeeItem($this->employee, ['serial_number' => 'sn-match-1']);

    employeeItemsRun(['--as' => $this->actor->email]);

    $asset->refresh();
    expect(Asset::query()->count())->toBe(1)
        ->and($asset->status)->toBe(AssetStatus::InUse)
        ->and($asset->employee_id)->toBe($this->employee->id)
        ->and($asset->openCustody->handed_at->format('Y-m-d'))->toBe('2024-03-05');
});

test('an asset held by someone else, or not in stock, is left alone and reported', function () {
    $held = Asset::factory()->inStock()->forCity($this->city)->create(['serial_number' => 'SN-HELD']);
    $broken = Asset::factory()->broken()->forCity($this->city)->create(['serial_number' => 'SN-BROKEN']);
    $mine = Asset::factory()->inStock()->forCity($this->city)->create(['serial_number' => 'SN-MINE']);
    $this->actingAs($this->actor);
    app(AssignAsset::class)->handle($held, HolderType::Employee, $this->other->id, AssetCondition::Good);
    app(AssignAsset::class)->handle($mine, HolderType::Employee, $this->employee->id, AssetCondition::Good);
    $first = employeeItem($this->employee, ['serial_number' => 'SN-HELD']);
    $second = employeeItem($this->employee, ['serial_number' => 'SN-BROKEN']);
    employeeItem($this->employee, ['serial_number' => 'SN-MINE']);
    $before = employeeItemsCounts();
    $report = storage_path('framework/testing/tmp-i11/employee-items-report.csv');

    [, $output] = employeeItemsRun(['--as' => $this->actor->email, '--report' => $report]);

    expect(employeeItemsCounts())->toBe($before)
        ->and($held->fresh()->employee_id)->toBe($this->other->id)
        ->and($broken->fresh()->status)->toBe(AssetStatus::Broken)
        ->and($broken->fresh()->openCustody)->toBeNull()
        ->and(str_replace('"', '', file_get_contents($report)))->toContain("employee_items,{$first->id},serial_number,not changed: the asset is held by someone else")
        ->toContain("employee_items,{$second->id},serial_number,not changed: the asset is not in stock")
        ->and($output)->toContain('Skipped');
});

test('rows the maps or HR do not understand are review rows and write nothing', function () {
    $noCity = Employee::factory()->create(['first_name_en' => 'Nocity', 'last_name_en' => 'Person']);
    $unknownItem = employeeItem($this->employee, ['item' => 'Flux Capacitor']);
    $unknownStatus = employeeItem($this->employee, ['item' => 'Laptop', 'status' => 'Zorbled']);
    $noEmployee = employeeItem($this->employee, ['item' => 'Laptop']);
    Schema::disableForeignKeyConstraints();
    DB::table('employee_items')->where('id', $noEmployee->id)->update(['employee_id' => 999999]);
    Schema::enableForeignKeyConstraints();
    $cityless = employeeItem($noCity, ['item' => 'Laptop']);
    $sold = employeeItem($this->employee, ['item' => 'Laptop', 'status' => 'Sold']);
    $before = employeeItemsCounts();
    $report = storage_path('framework/testing/tmp-i11/employee-items-review.csv');

    [$code, $output] = employeeItemsRun(['--as' => $this->actor->email, '--report' => $report]);
    $csv = str_replace('"', '', file_get_contents($report));

    expect($code)->toBe(0)
        ->and(employeeItemsCounts())->toBe($before)
        ->and($csv)->toContain("employee_items,{$unknownItem->id},item,needs review: unknown category")
        ->toContain("employee_items,{$unknownStatus->id},status,needs review: unknown status")
        ->toContain("employee_items,{$noEmployee->id},employee_id,needs review: employee not found in HR")
        ->toContain("employee_items,{$cityless->id},employee_id,needs review: the employee has no city")
        ->toContain("employee_items,{$sold->id},status,needs review: sold or disposed")
        ->and($output)->toContain('Flux Capacitor');
});

test('a second run writes nothing', function () {
    employeeItem($this->employee, ['serial_number' => 'SN-ONCE']);
    employeeItem($this->employee, ['item' => 'Mouse', 'serial_number' => null]);
    employeeItem($this->other, ['item' => 'Laptop', 'serial_number' => null, 'status' => 'Broken']);

    employeeItemsRun(['--as' => $this->actor->email]);
    $after = employeeItemsCounts();
    [$code] = employeeItemsRun(['--as' => $this->actor->email]);

    expect($code)->toBe(0)
        ->and(Asset::query()->count())->toBe(3)
        ->and(Custody::query()->count())->toBe(3)
        ->and(employeeItemsCounts())->toBe($after)
        ->and(Asset::query()->where('status', AssetStatus::Broken)->count())->toBe(1);
});

test('a dry run writes nothing', function () {
    employeeItem($this->employee, ['serial_number' => 'SN-DRY']);
    $before = employeeItemsCounts();

    [$code, $output] = employeeItemsRun(['--as' => $this->actor->email, '--dry-run' => true]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Dry run: nothing was saved.')
        ->and(employeeItemsCounts())->toBe($before)
        ->and(DB::table('inventory_tag_sequences')->count())->toBe(0);
});

test('neither the console nor the report holds a name, a serial or a note', function () {
    employeeItem($this->employee, ['item' => 'Unlisted Gadget', 'brand' => 'Secretbrand', 'serial_number' => 'SERIAL-SECRET-9', 'notes' => 'private note text']);
    employeeItem($this->employee, ['serial_number' => 'SERIAL-SECRET-8', 'notes' => 'another private note']);
    $report = storage_path('framework/testing/tmp-i11/employee-items-private.csv');

    [, $output] = employeeItemsRun(['--as' => $this->actor->email, '--report' => $report, '--dry-run' => true]);
    $text = $output.file_get_contents($report);

    foreach (['Zed', 'Holderson', 'Yan', 'Otherman', 'SERIAL-SECRET', 'private note', 'Secretbrand'] as $secret) {
        expect($text)->not->toContain($secret);
    }
});

test('the account must be named and allowed', function () {
    expect(employeeItemsRun()[0])->toBe(1);
    expect(employeeItemsRun(['--as' => 'nobody@example.test'])[0])->toBe(1);

    $weak = User::factory()->create();
    expect(employeeItemsRun(['--as' => $weak->email])[0])->toBe(1);
});
