<?php

use App\Models\Activity;
use App\Models\Permission;
use Database\Seeders\Inventory\InventoryCategorySeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Support\Import\CsvReader;
use Modules\Inventory\Support\Import\Profiles\CamerasProfile;

/*
| inventory:import, Cameras tab (I10 slice 2): only device columns are read.
| Every credential-looking column (user, password, pass, login, e-mail
| password, the account e-mail, the camera's address) is dropped by CsvReader
| before any row exists, so none of the invented secrets below reaches a
| table, the report, the console or the log. The GMAILS tab is refused by
| name before its file is opened.
*/

function camerasCsv(): string
{
    return base_path('tests/Fixtures/Inventory/cameras.csv');
}

/**
 * The invented secrets the fixture holds in its credential columns.
 *
 * @return list<string>
 */
function camerasSecrets(): array
{
    return [
        'cam-admin-71', 'cam-admin-72', 'Pw-Secret-9931', 'Pw-Secret-9932', 'Pass-Secret-4410', 'Pass-Secret-4411',
        'login-secret-x7', 'login-secret-x8', 'Mail-Secret-5521', 'Mail-Secret-5522', 'cams.account@example.invalid',
        'cams.backup@example.invalid', '10.9.8.71', '10.9.8.72',
    ];
}

/**
 * Every row of every table of the test database (and no other), as one string.
 */
function camerasEverythingStored(): string
{
    return collect(Schema::getTableListing(DB::connection()->getDatabaseName(), schemaQualified: false))
        ->map(fn (string $table): string => (string) json_encode(DB::table($table)->get()->all(), JSON_INVALID_UTF8_SUBSTITUTE))
        ->implode("\n");
}

beforeEach(function () {
    $this->seed(InventoryCategorySeeder::class);

    Activity::withoutRecording(function (): void {
        $city = City::factory()->create(['name_en' => 'Aleppo', 'slug' => 'ALP']);
        Center::factory()->create(['name_en' => 'Alpha Center', 'city_id' => $city->id]);

        $this->actor = User::factory()->create();

        foreach (['inventory.import', 'inventory.manage', 'inventory.assign', 'inventory.view-all'] as $permission) {
            $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    });

    $this->log = tempnam(sys_get_temp_dir(), 'i10').'.log';
    config(['logging.channels.i10-safety' => ['driver' => 'single', 'path' => $this->log, 'level' => 'debug']]);
    Log::setDefaultDriver('i10-safety');
});

test('the reader drops every credential column of the cameras tab before a row exists', function () {
    $profile = new CamerasProfile;
    $reader = CsvReader::open(camerasCsv(), $profile->keep(), $profile->drop());
    $rows = (string) json_encode(iterator_to_array($reader->rows()));

    expect($reader->dropped())->toBe(['User', 'Password', 'Pass', 'Login', 'E-mail Password', 'Email', 'IP'])
        ->and($reader->headers())->toBe(['Serial', 'Type', 'Brand', 'Model', 'City', 'Center', 'Location', 'Status', 'Notes']);

    foreach (camerasSecrets() as $secret) {
        expect($rows)->not->toContain($secret);
    }
});

test('cameras become assets from their device columns, and no secret reaches a table, the report, the console or the log', function () {
    $report = tempnam(sys_get_temp_dir(), 'i10').'.report.csv';

    $dry = Artisan::call('inventory:import', ['tab' => 'Cameras', 'csv' => camerasCsv(), '--as' => $this->actor->email, '--dry-run' => true]);
    $dryOutput = Artisan::output();
    $code = Artisan::call('inventory:import', ['tab' => 'cameras', 'csv' => camerasCsv(), '--as' => $this->actor->email, '--report' => $report]);
    $output = Artisan::output();
    Log::info('i10 safety check: the log channel works');

    $camera = Asset::query()->where('serial_number', 'CAM0001')->sole();
    $recorder = Asset::query()->where('serial_number', 'CAM0002')->sole();
    $written = (string) file_get_contents($report);
    $logged = (string) file_get_contents($this->log);
    $stored = camerasEverythingStored();

    expect([$dry, $code])->toBe([0, 0])
        ->and($camera->category->slug)->toBe('security-camera')
        ->and([$camera->brand, $camera->model])->toBe(['Hikvision', 'DS-2CD1043'])
        ->and($camera->status)->toBe(AssetStatus::InStock)
        ->and($camera->center->name_en)->toBe('Alpha Center')
        ->and($camera->notes)->toBe("[Cameras] Mounted high\n[Cameras] location: Main entrance")
        ->and($camera->holder_label)->toBeNull()
        ->and($recorder->category->slug)->toBe('dvr-nvr')
        ->and($recorder->status)->toBe(AssetStatus::Broken)
        ->and($recorder->notes)->toBe('[Cameras] location: Server room')
        ->and($written)->toContain('credential-like column (dropped unread)')
        ->and($logged)->toContain('i10 safety check');

    foreach (camerasSecrets() as $secret) {
        expect($stored)->not->toContain($secret)
            ->and($written)->not->toContain($secret)
            ->and($output)->not->toContain($secret)
            ->and($dryOutput)->not->toContain($secret)
            ->and($logged)->not->toContain($secret);
    }
});

test('the GMAILS tab is refused by name before its file is read', function () {
    $code = Artisan::call('inventory:import', ['tab' => 'GMAILS', 'csv' => camerasCsv(), '--as' => $this->actor->email]);
    $output = Artisan::output();

    expect($code)->toBe(1)
        ->and($output)->toContain('GMAILS')
        ->and($output)->toContain('never imported')
        ->and(Asset::query()->count())->toBe(0);

    foreach (camerasSecrets() as $secret) {
        expect($output)->not->toContain($secret);
    }
});
