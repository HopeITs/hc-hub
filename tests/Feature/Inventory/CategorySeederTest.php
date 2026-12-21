<?php

use Database\Factories\Inventory\CategoryFactory;
use Database\Seeders\Inventory\InventoryCategorySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\AuditResult;
use Modules\Inventory\Enums\CategoryGroup;
use Modules\Inventory\Enums\DisposalStatus;
use Modules\Inventory\Enums\DisposalType;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Enums\SimStatus;
use Modules\Inventory\Enums\TransferStatus;
use Modules\Inventory\Models\Category;

/*
| The inventory enums and the seeded category list (I03, contracts §1 and §2;
| ten categories added for the legacy sheet import, I10, 2026-12-18).
*/

/**
 * The 49 slugs in seed order, by group.
 *
 * @return array<string, list<string>>
 */
function expectedCategorySlugsByGroup(): array
{
    return [
        'it' => ['laptop', 'desktop-pc', 'all-in-one-pc', 'monitor', 'printer', 'scanner', 'projector', 'tablet', 'mobile-phone', 'ups', 'external-hard-drive', 'server'],
        'network' => ['router', 'switch', 'access-point', 'hub', 'modem', 'network-cabinet'],
        'security' => ['security-camera', 'dvr-nvr', 'fingerprint-device'],
        'media' => ['camera-body', 'lens', 'light', 'microphone', 'audio-recorder', 'gimbal', 'tripod-stand', 'camera-bag', 'drone', 'projection-screen'],
        'accessory' => [
            'keyboard', 'mouse', 'headset', 'webcam', 'speaker', 'charger-adapter', 'docking-station', 'flash-drive',
            'laptop-bag', 'cooling-pad', 'power-supply', 'presenter-pointer', 'power-bank', 'battery', 'memory-card', 'lens-filter', 'card-reader',
        ],
        'other' => ['other'],
    ];
}

test('seeding writes the 49 categories in order with the right group counts and flags', function () {
    $this->seed(InventoryCategorySeeder::class);

    $expected = expectedCategorySlugsByGroup();

    expect(DB::table('inventory_categories')->count())->toBe(49)
        ->and(DB::table('inventory_categories')->orderBy('sort')->pluck('slug')->all())->toBe(array_merge(...array_values($expected)));

    foreach ($expected as $group => $slugs) {
        expect(DB::table('inventory_categories')->where('group', $group)->count())->toBe(count($slugs));
    }

    expect(DB::table('inventory_categories')->where('requires_serial', 1)->count())->toBe(24)
        ->and(DB::table('inventory_categories')->where('has_specs', 1)->orderBy('sort')->pluck('slug')->all())
        ->toBe(['laptop', 'desktop-pc', 'all-in-one-pc', 'server'])
        ->and(DB::table('inventory_categories')->where('is_active', 0)->count())->toBe(0);

    foreach (DB::table('inventory_categories')->get() as $row) {
        expect($row->name_en)->not->toBe('')
            ->and($row->name_ar)->toMatch('/\p{Arabic}/u');
    }
});

test('a second run adds nothing and keeps every id', function () {
    $this->seed(InventoryCategorySeeder::class);
    $before = DB::table('inventory_categories')->orderBy('id')->pluck('slug', 'id')->all();

    $this->seed(InventoryCategorySeeder::class);

    expect(DB::table('inventory_categories')->orderBy('id')->pluck('slug', 'id')->all())->toBe($before);
});

test('a re-run leaves a switched-off category off and never deletes a row outside the list', function () {
    $this->seed(InventoryCategorySeeder::class);
    DB::table('inventory_categories')->where('slug', 'laptop')->update(['is_active' => 0]);
    $extra = Category::factory()->create(['slug' => 'custom-thing']);

    $this->seed(InventoryCategorySeeder::class);

    expect(DB::table('inventory_categories')->where('slug', 'laptop')->value('is_active'))->toBe(0)
        ->and(DB::table('inventory_categories')->where('id', $extra->id)->exists())->toBeTrue()
        ->and(DB::table('inventory_categories')->count())->toBe(50);
});

test('every case of every inventory enum has an english and an arabic label', function (string $enum) {
    foreach (['en', 'ar'] as $locale) {
        app()->setLocale($locale);

        foreach ($enum::cases() as $case) {
            $label = $case->label();

            expect($label)->not->toBe('')
                ->and($label)->not->toStartWith('enums.', "{$enum}::{$case->name} has no {$locale} label");

            if ($locale === 'ar') {
                expect($label)->toMatch('/\p{Arabic}/u');
            }
        }
    }
})->with([
    AssetStatus::class, AssetCondition::class, CategoryGroup::class, HolderType::class, TransferStatus::class,
    DisposalType::class, DisposalStatus::class, AuditResult::class, SimStatus::class,
]);

test('the enums carry exactly the contract cases and values', function (string $enum, array $cases) {
    $actual = [];
    foreach ($enum::cases() as $case) {
        $actual[$case->name] = $case->value;
    }

    expect($actual)->toBe($cases);
})->with([
    [AssetStatus::class, ['InUse' => 'in_use', 'InStock' => 'in_stock', 'Broken' => 'broken', 'Missing' => 'missing', 'Disposed' => 'disposed', 'Sold' => 'sold']],
    [AssetCondition::class, ['New' => 'new', 'Good' => 'good', 'Fair' => 'fair', 'Poor' => 'poor']],
    [CategoryGroup::class, ['It' => 'it', 'Network' => 'network', 'Security' => 'security', 'Media' => 'media', 'Accessory' => 'accessory', 'Other' => 'other']],
    [HolderType::class, ['Employee' => 'employee', 'Center' => 'center', 'Department' => 'department', 'Store' => 'store']],
    [TransferStatus::class, ['Draft' => 'draft', 'InTransit' => 'in_transit', 'Received' => 'received', 'Cancelled' => 'cancelled']],
    [DisposalType::class, ['Sold' => 'sold', 'Disposed' => 'disposed', 'Lost' => 'lost']],
    [DisposalStatus::class, ['Pending' => 'pending', 'Approved' => 'approved', 'Rejected' => 'rejected']],
    [AuditResult::class, ['Found' => 'found', 'Missing' => 'missing', 'Damaged' => 'damaged']],
    [SimStatus::class, ['Active' => 'active', 'Hybrid' => 'hybrid', 'Suspended' => 'suspended', 'Cancelled' => 'cancelled']],
]);

test('only disposed and sold are terminal and only in stock is assignable', function () {
    $terminal = array_filter(AssetStatus::cases(), fn (AssetStatus $status): bool => $status->isTerminal());
    $assignable = array_filter(AssetStatus::cases(), fn (AssetStatus $status): bool => $status->isAssignable());

    expect(array_values($terminal))->toBe([AssetStatus::Disposed, AssetStatus::Sold])
        ->and(array_values($assignable))->toBe([AssetStatus::InStock]);
});

test('the category model casts its group and flags', function () {
    $category = Category::factory()->create(['group' => CategoryGroup::Media, 'requires_serial' => true])->fresh();

    expect($category->group)->toBe(CategoryGroup::Media)
        ->and($category->requires_serial)->toBeTrue()
        ->and($category->has_specs)->toBeFalse()
        ->and($category->is_active)->toBeTrue()
        ->and($category->sort)->toBe(0);
});

test('a factory-made category gets the database defaults', function () {
    $id = CategoryFactory::new()->create()->id;

    $row = DB::table('inventory_categories')->find($id);

    expect($row->requires_serial)->toBe(0)
        ->and($row->has_specs)->toBe(0)
        ->and($row->is_active)->toBe(1)
        ->and($row->sort)->toBe(0);
});

test('the table refuses a duplicate slug and names the unique index', function () {
    Category::factory()->create(['slug' => 'laptop']);

    expect(fn () => Category::factory()->create(['slug' => 'laptop']))->toThrow(QueryException::class);

    $index = DB::selectOne(
        'select non_unique as non_unique from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ?',
        ['inventory_categories', 'inv_categories_slug_uq'],
    );

    expect($index)->not->toBeNull()
        ->and((int) $index->non_unique)->toBe(0);
});
