<?php

use App\Models\Permission;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Assets\CreateAsset;
use Modules\Inventory\Actions\Assets\UpdateAsset;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Support\AssetTagGenerator;

/*
| Asset tags {CITY}-{PROGRAM}-{0001} (I04, D4): one sequence per city and
| program, GEN without a program, never a silent fallback, never changed.
*/

function nextAssetTag(City $city, ?Program $program = null): string
{
    return app(AssetTagGenerator::class)->next($city, $program);
}

beforeEach(function () {
    $this->city = City::factory()->create(['slug' => 'dam']);
    $this->program = Program::factory()->unassigned()->create(['code' => 'sz-1']);
});

test('a tag is the city code, the program code and a four digit number', function () {
    expect(nextAssetTag($this->city, $this->program))->toBe('DAM-SZ1-0001')
        ->and(nextAssetTag($this->city, $this->program))->toBe('DAM-SZ1-0002');
});

test('each city and program pair counts on its own', function () {
    $otherProgram = Program::factory()->unassigned()->create(['code' => 'LP']);
    $otherCity = City::factory()->create(['slug' => 'ALP']);

    nextAssetTag($this->city, $this->program);

    expect(nextAssetTag($this->city, $otherProgram))->toBe('DAM-LP-0001')
        ->and(nextAssetTag($otherCity, $this->program))->toBe('ALP-SZ1-0001')
        ->and(nextAssetTag($this->city, $this->program))->toBe('DAM-SZ1-0002');
});

test('an asset without a program is tagged GEN', function () {
    expect(nextAssetTag($this->city))->toBe('DAM-GEN-0001')
        ->and(nextAssetTag($this->city))->toBe('DAM-GEN-0002');
});

test('a program without a usable code is refused, never turned into GEN', function (?string $code) {
    $program = Program::factory()->unassigned()->create(['code' => $code]);

    expect(fn () => nextAssetTag($this->city, $program))
        ->toThrow(InvalidAssetState::class, __('inventory.errors.program_without_code'));
})->with(['no code' => [null], 'only symbols' => ['--']]);

test('a city without a usable code is refused', function () {
    $city = City::factory()->create(['slug' => '---']);

    expect(fn () => nextAssetTag($city))->toThrow(InvalidAssetState::class, __('inventory.errors.city_without_code'));
});

test('a tag longer than 32 characters is refused', function () {
    $city = City::factory()->create(['slug' => 'ABCDEFGHIJKLMNOPQRST']);
    $program = Program::factory()->unassigned()->create(['code' => 'ABCDEFGHIJ']);

    expect(fn () => nextAssetTag($city, $program))->toThrow(InvalidAssetState::class, __('inventory.errors.tag_too_long'));
});

test('fifty calls in a row give fifty distinct tags', function () {
    $tags = collect(range(1, 50))->map(fn (): string => nextAssetTag($this->city, $this->program));

    expect($tags->unique())->toHaveCount(50)
        ->and($tags->last())->toBe('DAM-SZ1-0050');
});

test('a number whose tag already exists on an asset, even a trashed one, is skipped', function () {
    Asset::factory()->forCity($this->city)->create(['asset_tag' => 'DAM-GEN-0001'])->delete();

    expect(nextAssetTag($this->city))->toBe('DAM-GEN-0002');
});

test('the number grows past 9999', function () {
    DB::table('inventory_tag_sequences')->insert([
        'city_id' => $this->city->id, 'program_id' => null, 'last_number' => 9999, 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(nextAssetTag($this->city))->toBe('DAM-GEN-10000');
});

test('the tag does not change when the asset is updated', function () {
    $employee = Employee::factory()->create(['city_id' => $this->city->id]);
    $user = User::factory()->create(['employee_id' => $employee->id]);
    $user->givePermissionTo(Permission::findOrCreate('inventory.manage', 'web'));
    $this->actingAs($user->fresh());

    $asset = app(CreateAsset::class)->handle([
        'category_id' => Category::factory()->create()->id,
        'condition' => 'good',
        'city_id' => $this->city->id,
        'program_id' => $this->program->id,
    ]);

    $updated = app(UpdateAsset::class)->handle($asset, ['asset_tag' => 'FORGED-0001', 'program_id' => null, 'brand' => 'Dell']);

    expect($asset->asset_tag)->toBe('DAM-SZ1-0001')
        ->and($updated->asset_tag)->toBe('DAM-SZ1-0001')
        ->and($updated->brand)->toBe('Dell')
        ->and(Asset::query()->whereKey($asset->id)->value('asset_tag'))->toBe('DAM-SZ1-0001');
});
