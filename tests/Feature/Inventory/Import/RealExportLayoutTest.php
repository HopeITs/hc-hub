<?php

use App\Models\Activity;
use App\Models\Permission;
use Database\Seeders\Inventory\InventoryCategorySeeder;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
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

test('program words in the Center column are the city\'s Hope center; the Al-Wadi words are the Homs Rural center and set the city', function () {
    $homsRural = fn (): array => [
        'Homs', realLayoutCsv("Project,CENTER,USER,S.N,MODEL,BRAND,Item,Status\n,Micro Projects AlWadi,,PRG0009,,,Laptop,Not Used\n"),
    ];
    $beforeHomsRural = app(AssetImporter::class)->run(...$homsRural(), actor: $this->actor, dryRun: false);

    $hopeAleppo = Center::factory()->create(['name_en' => 'Christian Hope Center/Head Office', 'city_id' => City::query()->where('slug', 'ALP')->value('id')]);
    $hopeHoms = Center::factory()->create(['name_en' => 'Christian Hope Center', 'city_id' => City::query()->where('slug', 'HMS')->value('id')]);
    $rural = City::factory()->create(['name_en' => 'Homs Rural', 'slug' => 'RHO']);
    $mzaineh = Center::factory()->create(['name_en' => 'Christian Hope Center - Al Mzaineh', 'city_id' => $rural->id]);
    City::factory()->create(['name_en' => 'Latakia', 'slug' => 'LAT']);
    $microProject = Program::factory()->create(['name' => 'Micro Project', 'code' => 'T-MP', 'slug' => 'MP']);
    $sha8er = Program::factory()->create(['name' => 'Sha8er', 'code' => 'T-SH', 'slug' => 'Sha8er']);
    $hope = Program::factory()->create(['name' => 'Hope Center', 'code' => 'T-HC', 'slug' => 'HC']);

    $aleppo = app(AssetImporter::class)->run('Aleppo', realLayoutCsv(
        "i,Project,Center,User,Item,S.N,Status\n"
        ."1,,Sha8er,,Laptop,PRG0001,Not Used\n"
        ."2,HC,  micro   project ,,Laptop,PRG0002,Not Used\n"
    ), $this->actor, dryRun: false);
    $homs = app(AssetImporter::class)->run('Homs', realLayoutCsv(
        "Project,CENTER,USER,S.N,MODEL,BRAND,Item,Status\n"
        .",MICRO PROJECTS,,PRG0003,,,Laptop,Not Used\n"
        .",Micro Projects AlWadi,,PRG0004,,,Laptop,Not Used\n"
        .",AlWadi  Training Centre,,PRG0005,,,Laptop,Not Used\n"
        ."TC,Al-Wadi Training Center,,PRG0006,,,Laptop,Not Used\n"
        .",SZ Elsewhere,,PRG0007,,,Laptop,Not Used\n"
    ), $this->actor, dryRun: false);
    $latakia = app(AssetImporter::class)->run('Latakia', realLayoutCsv(
        "ID,Project,Center,USER,Item,S.N,Status\n"
        ."1,,Micro Projects,,Laptop,PRG0008,Not Used\n"
    ), $this->actor, dryRun: false);

    $placed = Asset::query()->whereNotNull('serial_number')->orderBy('serial_number')->get()
        ->mapWithKeys(fn (Asset $asset): array => [$asset->serial_number => [$asset->city_id, $asset->center_id, $asset->program_id]])->all();
    $homsId = $hopeHoms->city_id;

    expect($beforeHomsRural->needsReview)->toBe(1)
        ->and($beforeHomsRural->problems)->toContain(['row' => 2, 'column' => 'CENTER', 'reason' => AssetImportReport::Reasons['unknown_center']])
        ->and($placed)->toBe([
            'PRG0001' => [$hopeAleppo->city_id, $hopeAleppo->id, $sha8er->id],
            'PRG0002' => [$hopeAleppo->city_id, $hopeAleppo->id, $hope->id],
            'PRG0003' => [$homsId, $hopeHoms->id, $microProject->id],
            'PRG0004' => [$rural->id, $mzaineh->id, $microProject->id],
            'PRG0005' => [$rural->id, $mzaineh->id, null],
        ])
        ->and(Asset::query()->where('serial_number', 'PRG0004')->sole()->asset_tag)->toStartWith('RHO-')
        ->and([$aleppo->needsReview, $homs->needsReview, $latakia->needsReview])->toBe([0, 2, 1])
        ->and($homs->unmapped)->toBe(['Project' => ['TC' => 1], 'CENTER' => ['SZ Elsewhere' => 1]])
        ->and($latakia->problems)->toContain(['row' => 2, 'column' => 'Center', 'reason' => AssetImportReport::Reasons['unknown_center']]);
});

test('"TC" is the Training Center program once the hub has it, and waits in review before', function () {
    $rural = City::factory()->create(['name_en' => 'Homs Rural', 'slug' => 'RHO']);
    $mzaineh = Center::factory()->create(['name_en' => 'Christian Hope Center - Al Mzaineh', 'city_id' => $rural->id]);
    $csv = fn (string $serial): string => realLayoutCsv("Project,CENTER,USER,S.N,MODEL,BRAND,Item,Status\nTC,Al-Wadi Training Center,,{$serial},,,Laptop,Not Used\n");

    $before = app(AssetImporter::class)->run('Homs', $csv('PRG0101'), $this->actor, dryRun: false);
    $training = Program::factory()->create(['name' => 'Training Center', 'code' => 'T-TC', 'slug' => 'training-center']);
    $after = app(AssetImporter::class)->run('Homs', $csv('PRG0102'), $this->actor, dryRun: false);

    expect($before->needsReview)->toBe(1)
        ->and($before->problems)->toContain(['row' => 2, 'column' => 'Project', 'reason' => AssetImportReport::Reasons['unknown_program']])
        ->and($after->needsReview)->toBe(0)
        ->and(Asset::query()->where('serial_number', 'PRG0102')->sole()->only(['city_id', 'center_id', 'program_id']))
        ->toBe(['city_id' => $rural->id, 'center_id' => $mzaineh->id, 'program_id' => $training->id]);
});
