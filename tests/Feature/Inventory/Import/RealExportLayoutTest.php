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
| media row whose type is no category word takes its group's. Header names
| are the real ones; every value is invented.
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
