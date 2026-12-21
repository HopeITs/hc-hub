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
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\Import\AssetImporter;

/*
| inventory:import, cross-tab merge (I10 slice 2): the same serial in several
| tabs is one asset. The city tab decides where it is, its status and holder;
| the Communication tab only adds detail (its Media category group, notes,
| past holders, blank fields) and never moves it. Whichever tab is imported first, the
| asset ends the same; a second run of both changes nothing. Invented data
| under the real header names; the real Communication export has no Center
| column, the fixture adds one so the merge can run in both orders.
*/

function mergeCsv(string $name): string
{
    return base_path("tests/Fixtures/Inventory/{$name}");
}

function mergeTemp(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'i10').'.csv';
    file_put_contents($path, $content);

    return $path;
}

/**
 * @param  list<array{0: string, 1: string}>  $tabs
 */
function mergeImport(array $tabs, User $actor): void
{
    foreach ($tabs as [$tab, $file]) {
        app(AssetImporter::class)->run($tab, mergeCsv($file), $actor, dryRun: false);
    }
}

/**
 * Every asset by serial, as the register reads it (no ids, tags or legacy keys).
 *
 * @return array<string, array<string, mixed>>
 */
function mergeState(): array
{
    $state = [];

    foreach (Asset::query()->with(['category', 'city', 'center', 'employee', 'custodies.employee'])->orderBy('serial_number')->get() as $asset) {
        $open = $asset->custodies->firstWhere('returned_at', null);

        $state[$asset->serial_number] = [
            'city' => $asset->city->name_en,
            'center' => $asset->center?->name_en,
            'status' => $asset->status->value,
            'condition' => $asset->condition->value,
            'holder' => $asset->holder_type->value,
            'employee' => $asset->employee?->first_name_en,
            'category' => $asset->category->slug,
            'brand' => $asset->brand,
            'model' => $asset->model,
            'notes' => $asset->notes,
            'open_custody' => $open === null ? null : [$open->employee?->first_name_en, $open->handed_at->toDateString()],
            'past_holders' => $asset->custodies->whereNotNull('returned_at')->map(fn (Custody $custody): ?string => $custody->employee?->first_name_en)->sort()->values()->all(),
        ];
    }

    return $state;
}

beforeEach(function () {
    $this->seed(InventoryCategorySeeder::class);

    Activity::withoutRecording(function (): void {
        $aleppo = City::factory()->create(['name_en' => 'Aleppo', 'slug' => 'ALP']);
        $homs = City::factory()->create(['name_en' => 'Homs', 'slug' => 'HMS']);
        Center::factory()->create(['name_en' => 'Alpha Center', 'city_id' => $aleppo->id]);
        Center::factory()->create(['name_en' => 'Beta Center', 'city_id' => $homs->id]);
        Employee::factory()->create(['first_name_en' => 'Test Holder', 'last_name_en' => 'One', 'city_id' => $aleppo->id]);
        Employee::factory()->create(['first_name_en' => 'Former', 'last_name_en' => 'Holder', 'city_id' => $aleppo->id, 'is_active' => false]);
        Employee::factory()->create(['first_name_en' => 'Media', 'last_name_en' => 'Person', 'city_id' => $aleppo->id]);

        $this->actor = User::factory()->create();

        foreach (['inventory.import', 'inventory.manage', 'inventory.assign', 'inventory.view-all'] as $permission) {
            $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    });
});

test('the asset ends the same whichever tab is imported first', function (array $tabs) {
    mergeImport($tabs, $this->actor);

    expect(Asset::query()->count())->toBe(3)
        ->and(mergeState())->toBe([
            'MRG0001' => [
                'city' => 'Aleppo', 'center' => 'Alpha Center', 'status' => 'in_use', 'condition' => 'good',
                'holder' => 'employee', 'employee' => 'Test Holder', 'category' => 'laptop',
                'brand' => 'Dell', 'model' => 'Latitude 7400',
                'notes' => "City note\n[Aleppo] previous users not matched: Ghost Person\n[Communication] Comm note",
                'open_custody' => ['Test Holder', now()->toDateString()],
                'past_holders' => ['Former', 'Media'],
            ],
            'MRG0002' => [
                'city' => 'Aleppo', 'center' => 'Alpha Center', 'status' => 'in_stock', 'condition' => 'good',
                'holder' => 'store', 'employee' => null, 'category' => 'camera-body',
                'brand' => 'Canon', 'model' => 'EOS 80D',
                'notes' => null,
                'open_custody' => null,
                'past_holders' => [],
            ],
            'MRG0003' => [
                'city' => 'Aleppo', 'center' => 'Alpha Center', 'status' => 'in_stock', 'condition' => 'good',
                'holder' => 'store', 'employee' => null, 'category' => 'laptop',
                'brand' => 'HP', 'model' => 'ProBook 450',
                'notes' => null,
                'open_custody' => null,
                'past_holders' => [],
            ],
        ]);
})->with([
    'city tab first' => [[['Aleppo', 'merge-city.csv'], ['Communication', 'merge-communication.csv']]],
    'communication tab first' => [[['Communication', 'merge-communication.csv'], ['Aleppo', 'merge-city.csv']]],
]);

test('a second run of both tabs changes nothing', function (array $tabs) {
    mergeImport($tabs, $this->actor);

    $snapshot = fn (): array => [
        DB::table('inventory_assets')->orderBy('id')->get()->all(),
        DB::table('inventory_custodies')->orderBy('id')->get()->all(),
        DB::table('inventory_tag_sequences')->orderBy('id')->get()->all(),
    ];
    $before = $snapshot();

    $this->travel(1)->hours();
    mergeImport($tabs, $this->actor);
    $again = app(AssetImporter::class)->run('Communication', mergeCsv('merge-communication.csv'), $this->actor, dryRun: false);

    expect($snapshot())->toEqual($before)
        ->and($again->created)->toBe(0)
        ->and($again->updated)->toBe(0)
        ->and($again->skipped)->toBe(3);
})->with([
    'city tab first' => [[['Aleppo', 'merge-city.csv'], ['Communication', 'merge-communication.csv']]],
    'communication tab first' => [[['Communication', 'merge-communication.csv'], ['Aleppo', 'merge-city.csv']]],
]);

test('another tab never moves an asset its city tab placed, and says so in the report', function () {
    mergeImport([['Aleppo', 'merge-city.csv']], $this->actor);
    $file = mergeTemp("S.N,Item,Type,City,Center,USER\nMRG0003,ThinkPad T14,Laptop,Homs,Beta Center,Media Person\n");
    $report = mergeTemp('');

    $code = Artisan::call('inventory:import', ['tab' => 'communication', 'csv' => $file, '--as' => $this->actor->email, '--report' => $report]);
    $output = Artisan::output();
    $lines = array_map(fn (string $line): array => str_getcsv($line, escape: ''), array_values(array_filter(explode("\n", (string) file_get_contents($report)))));
    $asset = Asset::query()->where('serial_number', 'MRG0003')->sole();

    expect($code)->toBe(0)
        ->and($asset->city->name_en)->toBe('Aleppo')
        ->and($asset->center->name_en)->toBe('Alpha Center')
        ->and($asset->legacy_source)->toBe('Aleppo')
        ->and($asset->custodies()->whereNotNull('returned_at')->count())->toBe(1)
        ->and($lines)->toContain(['Communication', '2', 'City', 'location differs from the register: not moved'])
        ->and($output)->not->toContain('Media Person')
        ->and($output)->not->toContain('MRG000');
});

test('a city tab does not take over an asset another tab placed elsewhere; the row waits for review', function () {
    mergeImport([['Communication', 'merge-communication.csv']], $this->actor);
    $file = mergeTemp("S.N,Item,Status,User,Center\nMRG0003,Laptop,In Use,Test Holder One,\n");

    $report = app(AssetImporter::class)->run('Aleppo', $file, $this->actor, dryRun: false);
    $asset = Asset::query()->where('serial_number', 'MRG0003')->sole();

    expect($report->needsReview)->toBe(1)
        ->and($report->problems)->toContain(['row' => 2, 'column' => 'Center', 'reason' => 'needs review: placed elsewhere by another tab (move it with a transfer)'])
        ->and($asset->legacy_source)->toBe('Communication')
        ->and($asset->center->name_en)->toBe('Alpha Center')
        ->and($asset->custodies()->count())->toBe(0);
});
