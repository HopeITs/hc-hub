<?php

use App\Models\Activity;
use App\Models\Permission;
use Database\Seeders\Inventory\InventoryCategorySeeder;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Support\Import\AssetImporter;
use Modules\Inventory\Support\Import\AssetImportReport;
use Modules\Inventory\Support\Import\CsvReader;

/*
| inventory:import against the real export layouts (I10 dry run): a repeated
| header keeps its own column ("City #2"), the sheets' checked ticks,
| "Column N" and Homs' phone-plan columns are known and not read, a "Number"
| row is a phone line (the SIM import's), a serial the spreadsheet rounded or
| an earlier city tab already listed waits for review, a "0" serial or a "-"
| user means none, a date cell holding text keeps its text as a note, and a
| media row whose type is no category word takes its group's. The value
| decisions of 2026-12-18 map the listed item, type and holder words; other
| words still wait for review. Header names are the real ones; every value is
| invented.
*/

function realLayoutCsv(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'i10').'.csv';
    file_put_contents($path, $content);

    return $path;
}

beforeEach(function () {
    $this->seed(InventoryCategorySeeder::class);

    Activity::withoutRecording(function (): void {
        $aleppo = City::factory()->create(['name_en' => 'Aleppo', 'slug' => 'ALP']);
        $homs = City::factory()->create(['name_en' => 'Homs', 'slug' => 'HMS']);
        Center::factory()->create(['name_en' => 'Alpha Center', 'city_id' => $aleppo->id]);
        Center::factory()->create(['name_en' => 'Beta Center', 'city_id' => $homs->id]);

        $this->actor = User::factory()->create();

        foreach (['inventory.import', 'inventory.manage', 'inventory.assign', 'inventory.view-all'] as $permission) {
            $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    });
});

test('a repeated header keeps its own column, named by its place', function () {
    $reader = CsvReader::open(realLayoutCsv("Laptop,SN,City,Center,New user,City,Center\nX,Y,Homs,Beta Center,-,Aleppo,Alpha Center\n"), ['new user']);

    expect($reader->headers())->toBe(['Laptop', 'SN', 'City', 'Center', 'New user', 'City #2', 'Center #2'])
        ->and(iterator_to_array($reader->rows())[2])->toMatchArray(['City' => 'Homs', 'City #2' => 'Aleppo', 'Center #2' => 'Alpha Center']);
});

test('the Homs layout: phone lines, rounded or listed serials, "0" and "-" as none, date text as a note', function () {
    app(AssetImporter::class)->run('Aleppo', realLayoutCsv("i,Center,User,Item,BRAND,MODEL,S.N,Status\n1,Alpha Center,,Laptop,,,ALP0001,Not Used\n"), $this->actor, dryRun: false);

    $homs = "Project,CENTER,USER,S.N,MODEL,BRAND,Item,Status,Notes,Old Users,Purchace Date,Entry Date,رقم الفاتورة,CPU,Display Card,RAM,HDD,SSD,حد ائتماني,باقة دقائق,باقة رسائل,باقة انترنت,Column 1\n"
        .",Beta Center,,TST9001,X1,Acme,Laptop,Not Used,,,,received from the other center on 1/2/2023,,,,,,,,,,,\n"
        .",Beta Center,,,,,Number,In Use,,,,,,,,,,,9,100,50,2GB,\n"
        .",Beta Center,,1.23457E+12,,,Laptop,Not Used,,,,,,,,,,,,,,,\n"
        .",Beta Center,,0,,,Monitor,Not Used,,,,,,,,,,,,,,,\n"
        .",Beta Center,,ALP0001,,,Laptop,Not Used,,,,,,,,,,,,,,,\n"
        .",Beta Center,-,TST9002,,,Laptop,In Use,,,,,,,,,,,,,,,\n";

    $report = app(AssetImporter::class)->run('Homs', realLayoutCsv($homs), $this->actor, dryRun: false);
    $dated = Asset::query()->where('serial_number', 'TST9001')->sole();
    $unnamed = Asset::query()->where('legacy_source', 'Homs')->where('legacy_row', 5)->sole();

    expect($report->unknownHeaders)->toBe([])
        ->and($report->rowsRead)->toBe(6)
        ->and($report->created)->toBe(3)
        ->and($report->simLines)->toBe(1)
        ->and($report->needsReview)->toBe(2)
        ->and($report->problems)->toContain(['row' => 3, 'column' => 'Item', 'reason' => AssetImportReport::Reasons['sim_line']])
        ->and($report->problems)->toContain(['row' => 4, 'column' => 'S.N', 'reason' => AssetImportReport::Reasons['serial_rounded']])
        ->and($report->problems)->toContain(['row' => 6, 'column' => 'S.N', 'reason' => AssetImportReport::Reasons['serial_in_other_city']])
        ->and($dated->entered_at)->toBeNull()
        ->and($dated->notes)->toBe('[Homs] entry date (not a date): received from the other center on 1/2/2023')
        ->and($unnamed->serial_number)->toBeNull()
        ->and($unnamed->category->slug)->toBe('monitor')
        ->and(Asset::query()->where('serial_number', 'TST9002')->sole()->holder_label)->toBeNull()
        ->and(Asset::query()->where('serial_number', 'ALP0001')->sole()->legacy_source)->toBe('Aleppo')
        ->and(Asset::query()->count())->toBe(4);
});

test('the Communication layout: Item is the model, Type the category, Group its fallback, the second City not read', function () {
    $file = "F,Item,Type,Group,BRAND,City,Project,USER,Status,Notes,Entry Date,S.N,Visually checked,,Count of Body,City\n"
        ."1,Softbox 60,SoftBox,Light,Godox,Aleppo,,,,,,COM0001,TRUE,,4,Homs\n"
        ."2,Field Kit,Kit,Audio,Rode,Aleppo,,,,,,COM0002,FALSE,,,\n";

    $report = app(AssetImporter::class)->run('Communication', realLayoutCsv($file), $this->actor, dryRun: false);
    $light = Asset::query()->sole();

    expect($report->unknownHeaders)->toBe([])
        ->and($report->created)->toBe(1)
        ->and($report->needsReview)->toBe(1)
        ->and($report->unmapped)->toBe(['Type' => ['Kit' => 1]])
        ->and($light->category->slug)->toBe('light')
        ->and([$light->brand, $light->model])->toBe(['Godox', 'Softbox 60'])
        ->and($light->city->name_en)->toBe('Aleppo')
        ->and($light->status)->toBe(AssetStatus::InStock);
});

/**
 * @return array<string, string> serial => category slug
 */
function realLayoutCategories(): array
{
    return Asset::query()->with('category')->whereNotNull('serial_number')->get()
        ->mapWithKeys(fn (Asset $asset): array => [$asset->serial_number => $asset->category->slug])->all();
}

test('the decided item and holder words: categories, the center as holder, the rest still reviewed', function () {
    $file = "i,Center,User,Item,S.N,Status\n"
        ."1,Alpha Center,,Printer & scanner,DEC0001,Not Used\n"
        ."2,Alpha Center,,Time Attendance Machine,DEC0002,Not Used\n"
        ."3,Alpha Center,,Hard,DEC0003,Not Used\n"
        ."4,Alpha Center,,4G hotspot adapter,DEC0004,Not Used\n"
        ."5,Alpha Center,,VR Camera,DEC0005,Not Used\n"
        ."6,Alpha Center,,Laptop Bag,DEC0006,Not Used\n"
        ."7,Alpha Center,,Cooling Pad,DEC0007,Not Used\n"
        ."8,Alpha Center,,Power supply,DEC0008,Not Used\n"
        ."9,Alpha Center,,Pointer,DEC0009,Not Used\n"
        ."10,Alpha Center,,Power Bank,DEC0010,Not Used\n"
        ."11,Alpha Center,,Roll-Up Screen,DEC0011,Not Used\n"
        ."12,Alpha Center,Office,Laptop,DEC0012,In Use\n"
        ."13,Alpha Center,Teachers,Laptop,DEC0013,In Use\n"
        ."14,Alpha Center,TEAM,Laptop,DEC0014,In Use\n"
        ."15,Alpha Center,Students,Laptop,DEC0015,In Use\n"
        ."16,Alpha Center,,Money Counter,DEC0016,Not Used\n"
        ."17,Alpha Center,,Laptop,DEC0001,Not Used\n";

    $report = app(AssetImporter::class)->run('Aleppo', realLayoutCsv($file), $this->actor, dryRun: false);
    $center = Center::query()->where('name_en', 'Alpha Center')->sole();
    $heldByCenter = Asset::query()->with('openCustody')->whereIn('serial_number', ['DEC0012', 'DEC0013', 'DEC0014', 'DEC0015'])->get();

    expect(realLayoutCategories())->toBe([
        'DEC0001' => 'printer', 'DEC0002' => 'fingerprint-device', 'DEC0003' => 'external-hard-drive', 'DEC0004' => 'router',
        'DEC0005' => 'camera-body', 'DEC0006' => 'laptop-bag', 'DEC0007' => 'cooling-pad', 'DEC0008' => 'power-supply',
        'DEC0009' => 'presenter-pointer', 'DEC0010' => 'power-bank', 'DEC0011' => 'projection-screen',
        'DEC0012' => 'laptop', 'DEC0013' => 'laptop', 'DEC0014' => 'laptop', 'DEC0015' => 'laptop',
    ])
        ->and($report->created)->toBe(15)
        ->and($report->unmatchedHolders)->toBe(0)
        ->and($report->custodies)->toBe(['center' => 4])
        ->and($report->needsReview)->toBe(2)
        ->and($report->unmapped)->toBe(['Item' => ['Money Counter' => 1]])
        ->and($report->problems)->toContain(['row' => 18, 'column' => 'S.N', 'reason' => AssetImportReport::Reasons['duplicate_serial']])
        ->and(Asset::query()->where('serial_number', 'DEC0001')->sole()->legacy_row)->toBe(2);

    foreach ($heldByCenter as $asset) {
        expect($asset->status)->toBe(AssetStatus::InUse)
            ->and($asset->holder_label)->toBeNull()
            ->and($asset->openCustody->center_id)->toBe($center->id);
    }
});

test('the decided Communication type words become their media accessories', function () {
    $file = "F,Item,Type,Group,BRAND,City,Project,USER,Status,Notes,Entry Date,S.N\n"
        ."1,NP-F970,Battery,Camera,Sony,Aleppo,,,,,,COM0101\n"
        ."2,Extreme 64GB,Card,Camera,SanDisk,Aleppo,,,,,,COM0102\n"
        ."3,UV 77mm,Filter,Camera,Hoya,Aleppo,,,,,,COM0103\n"
        ."4,Dual Slot,Card Reader,Camera,Lexar,Aleppo,,,,,,COM0104\n";

    $report = app(AssetImporter::class)->run('Communication', realLayoutCsv($file), $this->actor, dryRun: false);

    expect($report->needsReview)->toBe(0)
        ->and(realLayoutCategories())->toBe([
            'COM0101' => 'battery', 'COM0102' => 'memory-card', 'COM0103' => 'lens-filter', 'COM0104' => 'card-reader',
        ]);
});
