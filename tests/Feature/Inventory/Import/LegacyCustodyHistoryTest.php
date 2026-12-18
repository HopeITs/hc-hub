<?php

use App\Models\Activity;
use App\Models\Permission;
use Database\Seeders\Inventory\InventoryCategorySeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\Import\AssetImporter;

/*
| inventory:import, custody history (I10 slice 2): names in a city tab's Old
| Users cell, and the users a Study Zone Laptops row names, become closed
| custodies when they match one employee exactly (as holders do); other
| names become a note on the asset. History never moves an asset and is
| added once. No name reaches the console or the report. Invented data.
*/

function historyCsv(string $name): string
{
    return base_path("tests/Fixtures/Inventory/{$name}");
}

/**
 * @return array{0: int, 1: string}
 */
function historyRun(string $tab, string $file, User $actor, ?string $report = null): array
{
    $code = Artisan::call('inventory:import', [
        'tab' => $tab, 'csv' => historyCsv($file), '--as' => $actor->email, ...($report === null ? [] : ['--report' => $report]),
    ]);

    return [$code, Artisan::output()];
}

function historyAsset(string $serial): Asset
{
    return Asset::query()->where('serial_number', $serial)->sole();
}

beforeEach(function () {
    $this->seed(InventoryCategorySeeder::class);

    Activity::withoutRecording(function (): void {
        $this->city = City::factory()->create(['name_en' => 'Aleppo', 'slug' => 'ALP']);
        $this->center = Center::factory()->create(['name_en' => 'Alpha Center', 'city_id' => $this->city->id]);
        $this->holder = Employee::factory()->create(['first_name_en' => 'Test Holder', 'last_name_en' => 'One', 'city_id' => $this->city->id]);
        $this->former = Employee::factory()->create(['first_name_en' => 'Former', 'last_name_en' => 'Holder', 'city_id' => $this->city->id, 'is_active' => false]);
        $this->media = Employee::factory()->create(['first_name_en' => 'Media', 'last_name_en' => 'Person', 'city_id' => $this->city->id]);
        Employee::factory()->count(2)->create(['first_name_en' => 'Twin', 'last_name_en' => 'Name', 'city_id' => $this->city->id]);

        $this->actor = User::factory()->create();

        foreach (['inventory.import', 'inventory.manage', 'inventory.assign', 'inventory.view-all'] as $permission) {
            $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    });
});

test('matched old users become closed custodies before the current one, other names a note', function () {
    [$code] = historyRun('Aleppo', 'history-city.csv', $this->actor);

    $laptop = historyAsset('HST0001');
    $open = $laptop->custodies()->whereNull('returned_at')->sole();
    $past = $laptop->custodies()->whereNotNull('returned_at')->sole();
    $spare = historyAsset('HST0002');

    expect($code)->toBe(0)
        ->and($open->employee_id)->toBe($this->holder->id)
        ->and($laptop->entered_at->toDateString())->toBe('2024-03-15')
        ->and($past->employee_id)->toBe($this->former->id)
        ->and($past->holder_type)->toBe(HolderType::Employee)
        ->and($past->open_marker)->toBeNull()
        ->and($past->handed_by)->toBe($this->actor->id)
        ->and($past->received_by)->toBe($this->actor->id)
        ->and($past->handed_at->lessThanOrEqualTo($past->returned_at))->toBeTrue()
        ->and($past->returned_at->lessThan($open->handed_at))->toBeTrue()
        ->and($laptop->status)->toBe(AssetStatus::InUse)
        ->and($laptop->employee_id)->toBe($this->holder->id)
        ->and($laptop->notes)->toBe('[Aleppo] previous users not matched: Ghost Person')
        ->and($spare->custodies()->count())->toBe(0)
        ->and($spare->status)->toBe(AssetStatus::InStock)
        ->and($spare->notes)->toBe('[Aleppo] previous users not matched: Twin Name');
});

test('study zone rows add history and never move or hand over the asset', function () {
    historyRun('Aleppo', 'history-city.csv', $this->actor);
    $before = historyAsset('HST0001')->only(['city_id', 'center_id', 'status', 'holder_type', 'employee_id', 'asset_tag']);

    [$code] = historyRun('Study Zone Laptops', 'history-study-zone.csv', $this->actor);

    $laptop = historyAsset('HST0001');
    $new = historyAsset('HST0003');

    expect($code)->toBe(0)
        ->and($laptop->only(['city_id', 'center_id', 'status', 'holder_type', 'employee_id', 'asset_tag']))->toEqual($before)
        ->and($laptop->custodies()->whereNotNull('returned_at')->pluck('employee_id')->sort()->values()->all())->toBe([$this->former->id, $this->media->id])
        ->and($laptop->custodies()->whereNull('returned_at')->sole()->employee_id)->toBe($this->holder->id)
        ->and([$laptop->brand, $laptop->model])->toBe(['Dell', 'Latitude 5400'])
        ->and($laptop->notes)->toBe('[Aleppo] previous users not matched: Ghost Person')
        ->and($new->city_id)->toBe($this->city->id)
        ->and($new->center_id)->toBe($this->center->id)
        ->and($new->status)->toBe(AssetStatus::InStock)
        ->and($new->holder_type)->toBe(HolderType::Store)
        ->and($new->category->slug)->toBe('laptop')
        ->and($new->model)->toBe('Lenovo IdeaPad 3')
        ->and($new->notes)->toBeNull()
        ->and(Asset::query()->count())->toBe(3)
        ->and($new->custodies()->whereNotNull('returned_at')->sole()->employee_id)->toBe($this->former->id)
        ->and($new->custodies()->whereNull('returned_at')->exists())->toBeFalse();
});

test('a second run adds no history and no note', function () {
    historyRun('Aleppo', 'history-city.csv', $this->actor);
    historyRun('Study Zone Laptops', 'history-study-zone.csv', $this->actor);

    $before = [DB::table('inventory_custodies')->orderBy('id')->get()->all(), DB::table('inventory_assets')->orderBy('id')->get()->all()];

    $this->travel(1)->hours();
    historyRun('Aleppo', 'history-city.csv', $this->actor);
    $report = app(AssetImporter::class)->run('Study Zone Laptops', historyCsv('history-study-zone.csv'), $this->actor, dryRun: false);

    expect([DB::table('inventory_custodies')->orderBy('id')->get()->all(), DB::table('inventory_assets')->orderBy('id')->get()->all()])->toEqual($before)
        ->and($report->historyAdded)->toBe(0)
        ->and($report->updated)->toBe(0)
        ->and(Custody::query()->whereNotNull('returned_at')->count())->toBe(3);
});

test('no past holder name reaches the console or the report', function () {
    $file = tempnam(sys_get_temp_dir(), 'i10').'.report.csv';

    [, $city] = historyRun('Aleppo', 'history-city.csv', $this->actor, $file);
    $cityReport = (string) file_get_contents($file);
    [, $zone] = historyRun('Study Zone Laptops', 'history-study-zone.csv', $this->actor, $file);
    $zoneReport = (string) file_get_contents($file);

    foreach (['Former', 'Ghost Person', 'Media Person', 'Twin Name', 'Test Holder', 'HST000'] as $personal) {
        expect($city)->not->toContain($personal)
            ->and($zone)->not->toContain($personal)
            ->and($cityReport)->not->toContain($personal)
            ->and($zoneReport)->not->toContain($personal);
    }

    expect($city)->toContain('Past custodies added');
});
