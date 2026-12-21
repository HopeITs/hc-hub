<?php

use App\Models\Activity;
use App\Models\Permission;
use Database\Seeders\Inventory\InventoryCategorySeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Support\Import\AssetImporter;

/*
| inventory:import (I10 slice 1): a city tab of the legacy sheet, exported as
| CSV, becomes assets and custodies through CreateAsset / AssignAsset, in sheet
| order. The fixture is invented. Rows the value map does not know are listed
| for review and not imported; a second run changes nothing; a dry run writes
| nothing; neither the console nor the report file holds a name, a serial or
| the value of a dropped column.
*/

function cityTabCsv(): string
{
    return base_path('tests/Fixtures/Inventory/city-tab.csv');
}

/**
 * Runs the command and returns its exit code and everything it printed.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function cityTabRun(array $options = [], string $tab = 'Aleppo', ?string $path = null): array
{
    $code = Artisan::call('inventory:import', ['tab' => $tab, 'csv' => $path ?? cityTabCsv(), ...$options]);

    return [$code, Artisan::output()];
}

function cityTabTemp(string $content, string $suffix = '.csv'): string
{
    $path = tempnam(sys_get_temp_dir(), 'i10').$suffix;
    file_put_contents($path, $content);

    return $path;
}

/**
 * @param  list<string>  $permissions
 */
function cityTabActor(array $permissions = ['inventory.import', 'inventory.manage', 'inventory.assign', 'inventory.view-all']): User
{
    return Activity::withoutRecording(function () use ($permissions): User {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

/**
 * @return array<string, int>
 */
function cityTabCounts(): array
{
    return [
        'assets' => DB::table('inventory_assets')->count(),
        'custodies' => DB::table('inventory_custodies')->count(),
        'sequences' => DB::table('inventory_tag_sequences')->count(),
        'activities' => DB::table('activities')->count(),
    ];
}

function cityTabAsset(int $row): Asset
{
    return Asset::query()->where('legacy_source', 'Aleppo')->where('legacy_row', $row)->firstOrFail();
}

beforeEach(function () {
    $this->seed(InventoryCategorySeeder::class);

    Activity::withoutRecording(function (): void {
        $this->city = City::factory()->create(['name_en' => 'Aleppo', 'slug' => 'ALP']);
        $this->center = Center::factory()->create(['name_en' => 'Alpha Center', 'name_ar' => 'مركز ألفا', 'city_id' => $this->city->id]);
        $this->program = Program::factory()->create(['name' => 'Alpha Program', 'code' => 'ALPHA']);
        $this->media = Department::factory()->create(['name' => 'Media']);
        $this->holder = Employee::factory()->create([
            'first_name_en' => 'Test Holder', 'last_name_en' => 'One', 'first_name_ar' => 'حامل', 'last_name_ar' => 'تجريبي',
            'city_id' => $this->city->id,
        ]);
        Employee::factory()->count(2)->create(['first_name_en' => 'Twin', 'last_name_en' => 'Name', 'city_id' => $this->city->id]);
    });

    $this->actor = cityTabActor();
});

test('the city tab becomes assets and custodies, tagged in sheet order', function () {
    $before = cityTabCounts();

    [$code, $output] = cityTabRun(['--as' => $this->actor->email]);

    expect($code)->toBe(0)
        ->and($output)->not->toContain('Dry run')
        ->and(Asset::query()->count())->toBe(9)
        ->and(Custody::query()->count())->toBe(4)
        // I19-M2: every open custody is confirmed at the import run, so no hand-over alert follows.
        ->and(Custody::query()->open()->whereNull('acknowledged_at')->count())->toBe(0)
        ->and(DB::table('activities')->count())->toBe($before['activities']);

    $tags = Asset::query()->orderBy('legacy_row')->pluck('asset_tag', 'legacy_row')->all();
    expect($tags)->toBe([
        2 => 'ALP-ALPHA-0001', 3 => 'ALP-GEN-0001', 4 => 'ALP-ALPHA-0002', 5 => 'ALP-GEN-0002', 6 => 'ALP-GEN-0003',
        8 => 'ALP-GEN-0004', 9 => 'ALP-GEN-0005', 14 => 'ALP-GEN-0006', 15 => 'ALP-ALPHA-0003',
    ]);

    $laptop = cityTabAsset(2);
    $custody = $laptop->openCustody;
    expect($laptop->serial_number)->toBe('TSTSN0001')
        ->and($laptop->category->slug)->toBe('laptop')
        ->and([$laptop->brand, $laptop->model])->toBe(['Dell', 'Latitude 5400'])
        ->and($laptop->city_id)->toBe($this->city->id)
        ->and($laptop->center_id)->toBe($this->center->id)
        ->and($laptop->program_id)->toBe($this->program->id)
        ->and($laptop->notes)->toBe("Charger included\nbag")
        ->and($laptop->condition)->toBe(AssetCondition::Good)
        ->and($laptop->status)->toBe(AssetStatus::InUse)
        ->and($laptop->holder_type)->toBe(HolderType::Employee)
        ->and($laptop->employee_id)->toBe($this->holder->id)
        ->and($laptop->holder_label)->toBeNull()
        ->and($custody->employee_id)->toBe($this->holder->id)
        ->and($custody->handed_by)->toBe($this->actor->id)
        ->and($laptop->entered_at->toDateString())->toBe('2024-03-15')
        ->and($laptop->purchased_at->toDateString())->toBe('2024-01-10')
        ->and($laptop->invoice_number)->toBe('INV-T-0001')
        ->and($laptop->specs)->toBe(['cpu' => 'i5-8365U', 'ram' => '8GB', 'ssd' => '256GB']);

    $store = cityTabAsset(3);
    expect($store->status)->toBe(AssetStatus::InStock)
        ->and($store->holder_type)->toBe(HolderType::Store)
        ->and($store->category->slug)->toBe('desktop-pc')
        ->and($store->custodies()->count())->toBe(0);

    $router = cityTabAsset(4);
    expect($router->status)->toBe(AssetStatus::InUse)
        ->and($router->holder_type)->toBe(HolderType::Center)
        ->and($router->openCustody->center_id)->toBe($this->center->id)
        ->and($router->entered_at->toDateString())->toBe('2023-02-01');

    $camera = cityTabAsset(5);
    expect($camera->category->slug)->toBe('security-camera')
        ->and($camera->holder_type)->toBe(HolderType::Department)
        ->and($camera->department_id)->toBe($this->media->id);

    $mouse = cityTabAsset(8);
    expect($mouse->serial_number)->toBeNull()
        ->and($mouse->status)->toBe(AssetStatus::InStock);

    $broken = cityTabAsset(9);
    expect($broken->status)->toBe(AssetStatus::Broken)
        ->and($broken->condition)->toBe(AssetCondition::Poor)
        ->and($broken->holder_type)->toBe(HolderType::Store);

    $missing = cityTabAsset(15);
    expect($missing->status)->toBe(AssetStatus::Missing)
        ->and($missing->holder_type)->toBe(HolderType::Employee)
        ->and($missing->openCustody->employee_id)->toBe($this->holder->id)
        ->and($missing->entered_at->toDateString())->toBe('2022-01-01');

    expect(Asset::query()->whereIn('legacy_row', [7, 10, 11, 12, 13, 16])->exists())->toBeFalse();
});

test('an unmatched or ambiguous holder is kept as a label and the asset stays in stock', function () {
    $report = app(AssetImporter::class)->run('Aleppo', cityTabCsv(), $this->actor, dryRun: false);

    foreach ([6 => 'Unknown Person Zed', 14 => 'Twin Name'] as $row => $label) {
        $asset = cityTabAsset($row);

        expect($asset->status)->toBe(AssetStatus::InStock)
            ->and($asset->holder_type)->toBe(HolderType::Store)
            ->and($asset->employee_id)->toBeNull()
            ->and($asset->holder_label)->toBe($label)
            ->and($asset->custodies()->count())->toBe(0);
    }

    expect($report->created)->toBe(9)
        ->and($report->unmatchedHolders)->toBe(2)
        ->and($report->needsReview)->toBe(5)
        ->and($report->deferred)->toBe(1)
        ->and($report->rowsRead)->toBe(15)
        ->and(collect($report->problems)->where('row', 6)->pluck('column')->all())->toBe(['USER'])
        ->and(collect($report->problems)->where('row', 14)->pluck('column')->all())->toBe(['USER', 'Old Users'])
        ->and($report->unknownHeaders)->toBe(['Colour']);
});

test('an unknown status, category, center or program and a repeated serial are review lines in the report file', function () {
    $file = cityTabTemp('', '.report.csv');

    [$code, $output] = cityTabRun(['--as' => $this->actor->email, '--report' => $file]);

    $lines = array_map(fn (string $line): array => str_getcsv($line, escape: ''), array_values(array_filter(explode("\n", (string) file_get_contents($file)))));

    expect($code)->toBe(0)
        ->and($lines[0])->toBe(['tab', 'row', 'column', 'reason'])
        ->and($lines)->toContain(['Aleppo', '7', 'Status', 'needs review: unknown status'])
        ->and($lines)->toContain(['Aleppo', '10', 'Item', 'needs review: unknown category'])
        ->and($lines)->toContain(['Aleppo', '12', 'S.N', 'needs review: serial repeated in this tab'])
        ->and($lines)->toContain(['Aleppo', '13', 'Center', 'needs review: unknown center'])
        ->and($lines)->toContain(['Aleppo', '16', 'Project', 'needs review: unknown program'])
        ->and($lines)->toContain(['Aleppo', '11', 'Status', 'deferred: sold or disposed, waits for its disposal record'])
        ->and($lines)->toContain(['Aleppo', '6', 'USER', 'unmatched holder: kept as a label, in stock'])
        ->and($lines)->toContain(['Aleppo', '1', 'Colour', 'unknown column (not read)'])
        ->and($output)->toContain('Workin')
        ->and($output)->toContain('Spaceship')
        ->and(Asset::query()->where('legacy_row', 7)->exists())->toBeFalse();
});

test('a dry run writes nothing but still writes the report', function () {
    $before = cityTabCounts();
    $file = cityTabTemp('', '.report.csv');

    [$code, $output] = cityTabRun(['--as' => $this->actor->email, '--dry-run' => true, '--report' => $file]);

    expect($code)->toBe(0)
        ->and($output)->toContain('Dry run')
        ->and(cityTabCounts())->toBe($before)
        ->and((string) file_get_contents($file))->toContain('needs review: unknown status');
});

test('a second run on the same file changes nothing', function () {
    cityTabRun(['--as' => $this->actor->email]);

    $snapshot = fn (): array => [
        DB::table('inventory_assets')->orderBy('id')->get()->all(),
        DB::table('inventory_custodies')->orderBy('id')->get()->all(),
        DB::table('inventory_tag_sequences')->orderBy('id')->get()->all(),
        DB::table('activities')->count(),
    ];
    $before = $snapshot();

    $this->travel(1)->hours();

    [$code] = cityTabRun(['--as' => $this->actor->email]);
    $report = app(AssetImporter::class)->run('Aleppo', cityTabCsv(), $this->actor, dryRun: false);

    expect($code)->toBe(0)
        ->and($snapshot())->toEqual($before)
        ->and($report->created)->toBe(0)
        ->and($report->updated)->toBe(0)
        ->and($report->skipped)->toBe(9)
        ->and($report->needsReview)->toBe(5);
});

test('neither the console nor the report file holds a name, a serial or a dropped column value', function () {
    $file = cityTabTemp('', '.report.csv');

    [, $dryOutput] = cityTabRun(['--as' => $this->actor->email, '--dry-run' => true]);
    [, $output] = cityTabRun(['--as' => $this->actor->email, '--report' => $file]);
    $report = (string) file_get_contents($file);
    $stored = json_encode(DB::table('inventory_assets')->get()->all()).json_encode(DB::table('inventory_custodies')->get()->all());

    foreach (['Test Holder', 'Unknown Person', 'Twin Name', 'Old Person', 'tstsn', 'TSTSN', 's3cr3t', 'Charger', 'حامل'] as $personal) {
        expect($output)->not->toContain($personal)
            ->and($dryOutput)->not->toContain($personal)
            ->and($report)->not->toContain($personal);
    }

    expect($stored)->not->toContain('s3cr3t')
        ->and($output)->toContain('Password');
});

test('a tab without a profile, a missing actor and an actor without the import right are refused', function () {
    $before = cityTabCounts();
    $noImport = cityTabActor(['inventory.manage', 'inventory.assign', 'inventory.view-all']);

    [$gmails, $gmailsOutput] = cityTabRun(['--as' => $this->actor->email], 'GMAILS');
    [$nobody, $nobodyOutput] = cityTabRun();
    [$denied, $deniedOutput] = cityTabRun(['--as' => $noImport->email]);

    expect($gmails)->toBe(1)
        ->and($gmailsOutput)->toContain('No import profile')
        ->and($nobody)->toBe(1)
        ->and($nobodyOutput)->toContain('--as')
        ->and($denied)->toBe(1)
        ->and($deniedOutput)->toContain('inventory.import')
        ->and(cityTabCounts())->toBe($before);
});

test('headers match whatever their case and spacing, and a file without the required columns stops', function () {
    $loose = cityTabTemp("  SERIAL   number ,CATEGORY,status\nTSTSN0100,laptop,not used\n");
    $wrong = cityTabTemp("Foo,Bar\n1,2\n");

    $report = app(AssetImporter::class)->run('aleppo', $loose, $this->actor, dryRun: false);
    [$code, $output] = cityTabRun(['--as' => $this->actor->email], 'Aleppo', $wrong);

    expect($report->created)->toBe(1)
        ->and(Asset::query()->sole()->serial_number)->toBe('TSTSN0100')
        ->and($code)->toBe(1)
        ->and($output)->toContain('Foo')
        ->and($output)->toContain('Bar');
});

test('a holder who is not active is kept as a label instead of failing the row', function () {
    $this->holder->forceFill(['is_active' => false])->save();

    app(AssetImporter::class)->run('Aleppo', cityTabCsv(), $this->actor, dryRun: false);

    $laptop = cityTabAsset(2);

    expect($laptop->status)->toBe(AssetStatus::InStock)
        ->and($laptop->holder_label)->toBe('Test Holder One')
        ->and($laptop->asset_tag)->toBe('ALP-ALPHA-0001')
        ->and(cityTabAsset(4)->asset_tag)->toBe('ALP-ALPHA-0002')
        ->and($laptop->custodies()->count())->toBe(0);
});
