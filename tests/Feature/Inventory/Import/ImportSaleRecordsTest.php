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
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Disposal;

/*
| inventory:import --approver (I10 slice 2, on top of I13): a sold or
| disposed row, and every Extra Laptops row its "sold" column marks as no
| longer available, becomes an asset taken out of
| the register by an approved disposal: requested as --as, approved as
| --approver, so invariant 6 and the self-decision check hold. A sale
| without its price, currency or buyer waits as a pending sale record.
| Without --approver no sale is written; a laptop still available is placed
| in stock. No price, buyer or serial
| reaches the console or the report. Invented data.
*/

function saleCsv(string $name): string
{
    return base_path("tests/Fixtures/Inventory/{$name}");
}

/**
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function saleRun(string $tab, string $file, array $options): array
{
    $code = Artisan::call('inventory:import', ['tab' => $tab, 'csv' => saleCsv($file), ...$options]);

    return [$code, Artisan::output()];
}

/**
 * @param  list<string>  $permissions
 */
function saleAccount(array $permissions): User
{
    $user = User::factory()->create();

    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user;
}

function saleAsset(string $serial): ?Asset
{
    return Asset::query()->where('serial_number', $serial)->first();
}

/**
 * @return array<string, mixed>
 */
function saleSnapshot(): array
{
    return [
        DB::table('inventory_assets')->orderBy('id')->get()->all(),
        DB::table('inventory_disposals')->orderBy('id')->get()->all(),
        DB::table('inventory_custodies')->orderBy('id')->get()->all(),
        DB::table('activities')->count(),
    ];
}

beforeEach(function () {
    $this->seed(InventoryCategorySeeder::class);

    Activity::withoutRecording(function (): void {
        $city = City::factory()->create(['name_en' => 'Aleppo', 'slug' => 'ALP']);
        $this->center = Center::factory()->create(['name_en' => 'Alpha Center', 'city_id' => $city->id]);
        $this->buyer = Employee::factory()->create(['first_name_en' => 'Test Holder', 'last_name_en' => 'One', 'city_id' => $city->id]);

        $this->actor = saleAccount(['inventory.import', 'inventory.manage', 'inventory.assign', 'inventory.dispose', 'inventory.view-all']);
        $this->approver = saleAccount(['inventory.approve-disposal', 'inventory.view-all']);
    });
});

test('without an approver, sold rows are not written; a laptop still available is placed in stock', function () {
    [$code, $output] = saleRun('Extra Laptops', 'extra-laptops.csv', ['--as' => $this->actor->email]);

    $available = saleAsset('XTR0005');

    expect($code)->toBe(0)
        ->and(Asset::query()->pluck('serial_number')->all())->toBe(['XTR0005'])
        ->and($available->status)->toBe(AssetStatus::InStock)
        ->and($available->category->slug)->toBe('laptop')
        ->and($available->disposals()->exists())->toBeFalse()
        ->and(Disposal::query()->exists())->toBeFalse()
        ->and($output)->toContain('Deferred: sold or disposed');
});

test('with an approver, each complete sale becomes an asset sold through an approved disposal', function () {
    $report = tempnam(sys_get_temp_dir(), 'i10').'.report.csv';
    $activities = DB::table('activities')->count();

    [$code, $output] = saleRun('Extra Laptops', 'extra-laptops.csv', ['--as' => $this->actor->email, '--approver' => $this->approver->email, '--report' => $report]);

    $staff = saleAsset('XTR0001');
    $outside = saleAsset('XTR0002');
    $staffSale = Disposal::query()->where('asset_id', $staff->id)->sole();
    $outsideSale = Disposal::query()->where('asset_id', $outside->id)->sole();
    $written = (string) file_get_contents($report);
    $lines = array_map(fn (string $line): array => str_getcsv($line, escape: ''), array_values(array_filter(explode("\n", $written))));

    expect($code)->toBe(0)
        ->and($staff->status)->toBe(AssetStatus::Sold)
        ->and($staff->holder_type)->toBe(HolderType::Store)
        ->and($staff->category->slug)->toBe('laptop')
        ->and($staff->center_id)->toBeNull()
        ->and($staff->specs)->toBe(['cpu' => 'i5-8350U', 'ram' => '8GB', 'ssd' => '256GB'])
        ->and($staff->notes)->toBe('[Extra Laptops] Staff sale')
        ->and($staffSale->type)->toBe(DisposalType::Sold)
        ->and($staffSale->status)->toBe(DisposalStatus::Approved)
        ->and($staffSale->requested_by)->toBe($this->actor->id)
        ->and($staffSale->decided_by)->toBe($this->approver->id)
        ->and($staffSale->price)->toBe('4321.77')
        ->and($staffSale->currency)->toBe('USD')
        ->and($staffSale->buyer_employee_id)->toBe($this->buyer->id)
        ->and($staffSale->buyer_name)->toBeNull()
        ->and($staffSale->reason)->toContain('Extra Laptops')
        ->and($outside->status)->toBe(AssetStatus::Sold)
        ->and($outsideSale->price)->toBe('1987.65')
        ->and($outsideSale->currency)->toBe('USD')
        ->and($outsideSale->buyer_employee_id)->toBeNull()
        ->and($outsideSale->buyer_name)->toBe('Outside Buyer Name')
        ->and(saleAsset('XTR0003'))->toBeNull()
        ->and(saleAsset('XTR0005')->status)->toBe(AssetStatus::InStock)
        ->and($lines)->toContain(['Extra Laptops', '4', 'sold to', 'pending sale record: price, currency or buyer missing'])
        ->and($output)->toContain('Pending sale records')
        ->and($output)->toContain('Sold through an approved disposal')
        ->and(DB::table('activities')->count())->toBe($activities);

    foreach (['4321', '1987', '1,987', 'Outside Buyer', 'Test Holder', 'XTR000', 'Staff sale'] as $private) {
        expect($output)->not->toContain($private)
            ->and($written)->not->toContain($private);
    }
});

test('a second run with the approver changes nothing', function () {
    $options = ['--as' => $this->actor->email, '--approver' => $this->approver->email];
    saleRun('Extra Laptops', 'extra-laptops.csv', $options);
    $before = saleSnapshot();

    $this->travel(1)->hours();
    [$code, $output] = saleRun('Extra Laptops', 'extra-laptops.csv', $options);

    expect($code)->toBe(0)
        ->and(saleSnapshot())->toEqual($before)
        ->and($output)->toContain('Skipped (already there)');
});

test('a city tab sold or disposed row goes through an approved disposal too, and skips an asset already sold', function () {
    $options = ['--as' => $this->actor->email, '--approver' => $this->approver->email];

    saleRun('Aleppo', 'sale-city.csv', $options);

    $printer = saleAsset('XTR0004');
    $printerDisposal = Disposal::query()->where('asset_id', $printer->id)->sole();

    expect(saleAsset('XTR0001'))->toBeNull()
        ->and($printer->status)->toBe(AssetStatus::Disposed)
        ->and($printer->legacy_source)->toBe('Aleppo')
        ->and($printerDisposal->type)->toBe(DisposalType::Disposed)
        ->and($printerDisposal->status)->toBe(DisposalStatus::Approved)
        ->and($printerDisposal->price)->toBeNull();

    saleRun('Extra Laptops', 'extra-laptops.csv', $options);
    $before = saleSnapshot();
    saleRun('Aleppo', 'sale-city.csv', $options);

    expect(saleAsset('XTR0001')->status)->toBe(AssetStatus::Sold)
        ->and(saleSnapshot())->toEqual($before)
        ->and(Disposal::query()->count())->toBe(3);
});

test('the approver must be another account that holds approve-disposal in the city, and --as must hold dispose', function () {
    $noApprove = saleAccount(['inventory.view-all']);
    $noDispose = saleAccount(['inventory.import', 'inventory.manage', 'inventory.assign', 'inventory.view-all']);
    $before = saleSnapshot();

    [$self, $selfOutput] = saleRun('Aleppo', 'sale-city.csv', ['--as' => $this->actor->email, '--approver' => $this->actor->email]);
    [$denied, $deniedOutput] = saleRun('Aleppo', 'sale-city.csv', ['--as' => $this->actor->email, '--approver' => $noApprove->email]);
    [$unknown, $unknownOutput] = saleRun('Extra Laptops', 'extra-laptops.csv', ['--as' => $this->actor->email, '--approver' => 'nobody@example.invalid']);
    [$requester, $requesterOutput] = saleRun('Extra Laptops', 'extra-laptops.csv', ['--as' => $noDispose->email, '--approver' => $this->approver->email]);

    expect([$self, $denied, $unknown, $requester])->toBe([1, 1, 1, 1])
        ->and($selfOutput)->toContain('differ')
        ->and($deniedOutput)->toContain('inventory.approve-disposal')
        ->and($unknownOutput)->toContain('No account has the email')
        ->and($requesterOutput)->toContain('inventory.dispose')
        ->and(saleSnapshot())->toEqual($before);
});
