<?php

use App\Support\Modules\ModuleRegistry;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\License;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Support\Search\AssetSearchSource;
use Modules\Inventory\Support\Search\SimLineSearchSource;

require_once __DIR__.'/HubHelpers.php';

/*
| I17: Ask finds devices by tag, serial, brand or model through the same
| scope as the register, and SIM lines by number for the people who manage
| them. A licence key is never searchable: there is no licence source.
*/

/**
 * The rows Ask shows a viewer for one source: label => href.
 *
 * @return array<string, string>
 */
function hubAsk(User $user, string $source, string $query): array
{
    $results = Livewire::actingAs($user)->test('desk.ask')->set('query', $query)->instance()->results;
    $group = collect($results['groups'])->firstWhere('source', $source);

    return array_column($group['items'] ?? [], 'href', 'label');
}

beforeEach(function () {
    $this->city = City::factory()->create();
    $this->away = City::factory()->create();
});

test('the module registers an asset source and a SIM source, and no licence source', function () {
    $sources = app(ModuleRegistry::class)->searchSources();
    $classes = array_map(get_class(...), $sources);
    $keys = array_map(fn ($source): string => $source->key(), $sources);

    expect($classes)->toContain(AssetSearchSource::class, SimLineSearchSource::class)
        ->and($keys)->toContain('inventory-assets', 'inventory-sims')
        ->and(array_filter($keys, fn (string $key): bool => str_contains($key, 'licen')))->toBe([]);

    foreach ([AssetSearchSource::class, SimLineSearchSource::class] as $class) {
        $source = app($class);
        expect($source->words())->toContain($class === AssetSearchSource::class ? 'asset' : 'sim')
            ->and(collect($source->words())->contains(fn (string $word): bool => preg_match('/\p{Arabic}/u', $word) === 1))->toBeTrue()
            ->and($source->label())->not->toStartWith('inventory.hub')
            ->and($source->icon())->not->toBe('');
    }
});

test('no class of the search folder reads a licence key', function () {
    foreach (glob(base_path('modules/Inventory/Support/Search/*.php')) as $file) {
        expect(file_get_contents($file))->not->toContain('license_key')->and(file_get_contents($file))->not->toContain('License::');
    }
});

test('assets are found by tag, serial, brand or model inside the viewer scope', function () {
    $mine = Asset::factory()->forCity($this->city)->inStock()->create(['brand' => 'Dell', 'model' => 'Latitude 5420', 'serial_number' => 'SN-ALPHA-1']);
    $other = Asset::factory()->forCity($this->away)->inStock()->create(['brand' => 'Dell', 'model' => 'Latitude 7420', 'serial_number' => 'SN-ALPHA-2']);
    $operator = hubUser($this->city, ['inventory.view-city']);
    $everywhere = hubUser($this->city, ['inventory.view-all']);
    $source = app(AssetSearchSource::class);

    $titles = fn (User $user, string $term): array => array_column($source->search($user, $term, 10), 'title');

    expect($titles($operator, 'dell'))->toBe([$mine->asset_tag])
        ->and($titles($operator, 'latitude 5420'))->toBe([$mine->asset_tag])
        ->and($titles($operator, 'SN-ALPHA'))->toBe([$mine->asset_tag])
        ->and($titles($operator, $mine->asset_tag))->toBe([$mine->asset_tag])
        ->and($titles($operator, 'SN-ALPHA-2'))->toBe([])
        ->and($titles($everywhere, 'dell'))->toEqualCanonicalizing([$mine->asset_tag, $other->asset_tag]);
});

test('an employee with only view-own finds what they hold, and a user with no right finds nothing', function () {
    $holder = hubUser($this->city, ['inventory.view-own']);
    $held = hubHold(hubEmployee($holder), $this->city, true, ['brand' => 'Lenovo']);
    Asset::factory()->forCity($this->city)->inStock()->create(['brand' => 'Lenovo']);
    $nobody = hubUser($this->city, []);
    $source = app(AssetSearchSource::class);

    expect($source->allows($holder))->toBeTrue()
        ->and(array_column($source->search($holder, 'lenovo', 10), 'title'))->toBe([$held->asset_tag])
        ->and($source->allows($nobody))->toBeFalse()
        ->and($source->search($nobody, 'lenovo', 10))->toBe([]);
});

test('percent and underscore are matched literally and the limit holds', function () {
    $wild = Asset::factory()->forCity($this->city)->inStock()->create(['brand' => 'Pro_100%']);
    Asset::factory()->forCity($this->city)->inStock()->create(['brand' => 'ProX100Y']);
    Asset::factory()->forCity($this->city)->inStock()->count(4)->create(['brand' => 'Bulk']);
    $operator = hubUser($this->city, ['inventory.view-city']);
    $source = app(AssetSearchSource::class);

    expect(array_column($source->search($operator, '%', 10), 'title'))->toBe([$wild->asset_tag])
        ->and(array_column($source->search($operator, '_100', 10), 'title'))->toBe([$wild->asset_tag])
        ->and($source->search($operator, 'bulk', 3))->toHaveCount(3)
        ->and($source->search($operator, '   ', 3))->toBe([])
        ->and($source->search($operator, 'bulk', 0))->toBe([]);
});

test('a row shows tag, category and identity but never a price, and leads to a page the viewer may open', function () {
    $asset = Asset::factory()->forCity($this->city)->inStock()->create(['brand' => 'HP', 'model' => 'EliteBook', 'serial_number' => 'SER-777', 'purchase_price' => '4321.00', 'currency' => 'USD', 'invoice_number' => 'INV-55']);
    $operator = hubUser($this->city, ['inventory.view-city']);
    $holder = hubUser($this->city, ['inventory.view-own']);
    $held = hubHold(hubEmployee($holder), $this->city, true, ['brand' => 'HP', 'model' => 'ProBook', 'purchase_price' => '4321.00']);

    $rows = app(AssetSearchSource::class)->search($operator, 'hp', 10);
    $row = collect($rows)->firstWhere('title', $asset->asset_tag);

    expect($row['href'])->toBe(route('inventory.assets.show', $asset))
        ->and($row['context'])->toContain('HP', 'EliteBook', 'SER-777')
        ->and(json_encode($rows))->not->toContain('4321')->and(json_encode($rows))->not->toContain('INV-55');

    $own = app(AssetSearchSource::class)->search($holder, 'probook', 10);
    expect($own)->toHaveCount(1)->and($own[0]['href'])->toBe(route('inventory.mine'))->and($own[0]['title'])->toBe($held->asset_tag);
});

test('Ask lists the asset rows under their own heading', function () {
    $asset = Asset::factory()->forCity($this->city)->inStock()->create(['brand' => 'Zebrawriter']);
    $operator = hubUser($this->city, ['inventory.view-city']);

    expect(hubAsk($operator, 'inventory-assets', 'zebrawriter'))->toBe([$asset->asset_tag => route('inventory.assets.show', $asset)])
        ->and(hubAsk($operator, 'inventory-assets', 'asset zebrawriter'))->toBe([$asset->asset_tag => route('inventory.assets.show', $asset)])
        ->and(hubAsk(hubUser($this->away, ['inventory.view-city']), 'inventory-assets', 'zebrawriter'))->toBe([]);
});

test('SIM lines are found by number only by people who manage them, inside their cities', function () {
    $line = SimLine::factory()->forCity($this->city)->create(['number' => '0933123456']);
    SimLine::factory()->forCity($this->away)->create(['number' => '0933123999']);
    SimLine::factory()->withoutCity()->create(['number' => '0933123777']);
    $manager = hubUser($this->city, ['inventory.sims.manage']);
    $everywhere = hubUser($this->city, ['inventory.sims.manage', 'inventory.view-all']);
    $viewer = hubUser($this->city, ['inventory.view-city']);
    $source = app(SimLineSearchSource::class);

    $rows = $source->search($manager, '0933123', 10);

    expect($source->allows($manager))->toBeTrue()
        ->and($source->allows($viewer))->toBeFalse()
        ->and($source->search($viewer, '0933123', 10))->toBe([])
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['title'])->toContain('0933')
        ->and($rows[0]['href'])->toBe(route('inventory.sims.index', ['search' => '0933123456']))
        ->and($source->search($manager, '+963 933 123 456', 10))->toHaveCount(1)
        ->and(count($source->search($everywhere, '0933123', 10)))->toBe(3)
        ->and($line->number)->toBe('0933123456')
        ->and(json_encode($rows))->not->toContain('balance')->and(json_encode($rows))->not->toContain('credit');
});

test('a licence key or product finds no inventory row', function () {
    License::factory()->forCity($this->city)->create(['product' => 'Zorbix Suite', 'license_key' => 'ZXK-SECRET-9999']);
    $admin = hubUser($this->city, ['inventory.view-all', 'inventory.licenses.manage', 'inventory.sims.manage', 'inventory.view-city']);

    foreach (['ZXK-SECRET-9999', 'SECRET', 'Zorbix'] as $term) {
        expect(app(AssetSearchSource::class)->search($admin, $term, 10))->toBe([])
            ->and(app(SimLineSearchSource::class)->search($admin, $term, 10))->toBe([]);

        foreach (app(ModuleRegistry::class)->searchSources() as $source) {
            if (str_starts_with($source->key(), 'inventory-')) {
                expect($source->search($admin, $term, 10))->toBe([]);
            }
        }
    }
});
