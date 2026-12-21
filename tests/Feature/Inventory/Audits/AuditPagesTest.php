<?php

use App\Models\Activity;
use App\Models\Permission;
use App\Support\Desk\Destinations;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Audits\AddAuditItem;
use Modules\Inventory\Actions\Audits\CloseAudit;
use Modules\Inventory\Actions\Audits\RecordAuditItem;
use Modules\Inventory\Actions\Audits\StartAudit;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\AuditResult;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\AuditItem;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Support\AuditSummary;
use Spatie\Permission\PermissionRegistrar;

/*
| The stock-take pages (I14 slice 2): who may open them, that another city's
| audit is a 404, that a row is saved by one small renderless request that
| refuses an asset which is not on this audit, that "found but not on the
| list" refuses an asset the user cannot see, the close confirmation, a closed
| audit with no record buttons, the CSV (and its formula guard), flat query
| counts with 300 items, and the Desk link. Tags, names and notes are invented.
*/

/**
 * A user whose employee works in $city, holding $permissions directly.
 *
 * @param  list<string>  $permissions
 */
function auditPageUser(City $city, array $permissions = ['inventory.audit', 'inventory.view-city']): User
{
    return Activity::withoutRecording(function () use ($city, $permissions): User {
        $user = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $city->id])->id]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

/**
 * @param  array<string, mixed>  $attributes
 */
function auditPageAsset(City $city, array $attributes = []): Asset
{
    return Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($city)->create($attributes));
}

/**
 * An audit started by a user who audits every city, so the page's own user keeps the scope the test gives them.
 */
function auditPageStart(City $city, ?Center $center = null): Audit
{
    $previous = auth()->user();
    $starter = auditPageUser($city, ['inventory.audit', 'inventory.view-all']);
    test()->actingAs($starter);

    try {
        return Activity::withoutRecording(fn (): Audit => app(StartAudit::class)->handle($city, $center));
    } finally {
        if ($previous !== null) {
            test()->actingAs($previous);
        } else {
            auth()->forgetGuards();
        }
    }
}

function auditPageItem(Audit $audit, Asset $asset): AuditItem
{
    return AuditItem::query()->where('audit_id', $audit->id)->where('asset_id', $asset->id)->sole();
}

/**
 * The queries a callback runs.
 *
 * @return list<string>
 */
function auditPageQueries(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $queries;
}

beforeEach(function () {
    [$this->city, $this->away, $this->center, $this->category] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create();

        return [$city, City::factory()->create(), Center::factory()->create(['city_id' => $city->id]), Category::factory()->create()];
    });

    $this->auditor = auditPageUser($this->city);
    $this->actingAs($this->auditor);
});

test('a guest is sent to the login page', function () {
    $audit = auditPageStart($this->city);
    auth()->forgetGuards();

    $this->get(route('inventory.audits.index'))->assertRedirect(route('login'));
    $this->get(route('inventory.audits.show', $audit))->assertRedirect(route('login'));
    $this->get(route('inventory.audits.export', $audit))->assertRedirect(route('login'));
});

test('without inventory.audit every audit page answers 403', function (array $permissions) {
    $audit = auditPageStart($this->city);
    $user = auditPageUser($this->city, $permissions);

    $this->actingAs($user)->get(route('inventory.audits.index'))->assertForbidden();
    $this->actingAs($user)->get(route('inventory.audits.show', $audit))->assertForbidden();
    $this->actingAs($user)->get(route('inventory.audits.export', $audit))->assertForbidden();
})->with([
    'no permission' => [[]],
    'view only' => [['inventory.view-city', 'inventory.view-all']],
]);

test('an auditor opens the history and an audit of their city', function () {
    $audit = auditPageStart($this->city);

    $this->actingAs($this->auditor)->get(route('inventory.audits.index'))->assertOk();
    $this->actingAs($this->auditor)->get(route('inventory.audits.show', $audit))->assertOk();
});

test('another city audit is a 404 and is not in the history', function () {
    $mine = auditPageStart($this->city);
    $theirs = auditPageStart($this->away);

    $this->actingAs($this->auditor)->get(route('inventory.audits.show', $theirs))->assertNotFound();
    $this->actingAs($this->auditor)->get(route('inventory.audits.export', $theirs))->assertNotFound();
    $this->actingAs($this->auditor)->get(route('inventory.audits.show', 999_999))->assertNotFound();

    $history = Livewire::actingAs($this->auditor)->test('inventory::audits.index')->instance()->audits;

    expect($history->pluck('id')->all())->toBe([$mine->id]);

    // An every-city auditor sees both.
    $everywhere = auditPageUser($this->city, ['inventory.audit', 'inventory.view-all']);

    expect(Livewire::actingAs($everywhere)->test('inventory::audits.index')->instance()->audits->pluck('id')->sort()->values()->all())
        ->toBe(collect([$mine->id, $theirs->id])->sort()->values()->all());
});

test('the history lists open audits first, then closed ones, with a recorded of total figure', function () {
    $closed = Activity::withoutRecording(fn (): Audit => Audit::factory()->closed()->create(['city_id' => $this->city->id, 'started_at' => now()->subDays(3)]));
    $open = Activity::withoutRecording(fn (): Audit => Audit::factory()->open()->create(['city_id' => $this->city->id, 'started_at' => now()->subDays(10)]));
    Activity::withoutRecording(function () use ($open): void {
        AuditItem::factory()->count(3)->create(['audit_id' => $open->id]);
        AuditItem::factory()->found()->count(2)->create(['audit_id' => $open->id]);
    });

    $component = Livewire::actingAs($this->auditor)->test('inventory::audits.index');
    $audits = $component->instance()->audits;

    expect($audits->pluck('id')->all())->toBe([$open->id, $closed->id])
        ->and((int) $audits->first()->items_count)->toBe(5)
        ->and((int) $audits->first()->recorded_count)->toBe(2);

    $component->assertSeeHtml('data-audit="'.$open->id.'"');
});

test('the history reads a flat number of queries however many audits there are', function () {
    // Rendered once first: the user-name directory is rebuilt when it meets a new account, which is not what is measured.
    $count = function (): int {
        Livewire::actingAs($this->auditor)->test('inventory::audits.index');

        return count(auditPageQueries(fn () => Livewire::actingAs($this->auditor)->test('inventory::audits.index')));
    };

    Activity::withoutRecording(fn () => Audit::factory()->closed()->count(2)->create(['city_id' => $this->city->id, 'center_id' => $this->center->id]));
    $few = $count();

    Activity::withoutRecording(fn () => Audit::factory()->closed()->count(12)->create(['city_id' => $this->city->id, 'center_id' => $this->center->id]));
    $many = $count();

    expect($many)->toBe($few)->and($many)->toBeLessThanOrEqual(25);
});

test('an auditor starts an audit of their city through the page and lands on it', function () {
    auditPageAsset($this->city);
    auditPageAsset($this->city);

    $component = Livewire::actingAs($this->auditor)->test('inventory::audits.index')
        ->call('openStart')
        ->assertSet('showStartModal', true)
        ->assertSeeHtml('data-test="start-submit"')
        ->set('startForm.city_id', (string) $this->city->id)
        ->call('startAudit');

    $audit = Audit::query()->sole();

    $component->assertRedirect(route('inventory.audits.show', $audit));

    expect($audit->city_id)->toBe($this->city->id)
        ->and($audit->center_id)->toBeNull()
        ->and($audit->started_by)->toBe($this->auditor->id)
        ->and($audit->items()->count())->toBe(2);
});

test('an audit of one center is started with its center', function () {
    Livewire::actingAs($this->auditor)->test('inventory::audits.index')
        ->call('openStart')
        ->set('startForm.city_id', (string) $this->city->id)
        ->set('startForm.center_id', (string) $this->center->id)
        ->call('startAudit');

    expect(Audit::query()->sole()->center_id)->toBe($this->center->id);
});

test('a city outside the scope, or a center of another city, starts nothing', function () {
    $away = auditPageAsset($this->away);
    $otherCenter = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->away->id]));

    Livewire::actingAs($this->auditor)->test('inventory::audits.index')
        ->call('openStart')
        ->set('startForm.city_id', (string) $this->away->id)
        ->call('startAudit')
        ->assertHasErrors('startForm.city_id');

    Livewire::actingAs($this->auditor)->test('inventory::audits.index')
        ->call('openStart')
        ->set('startForm.city_id', (string) $this->city->id)
        ->set('startForm.center_id', (string) $otherCenter->id)
        ->call('startAudit')
        ->assertHasErrors('startForm.center_id');

    expect(Audit::query()->count())->toBe(0)->and($away->exists)->toBeTrue();
});

test('the city picker offers only the cities the viewer audits', function () {
    $options = Livewire::actingAs($this->auditor)->test('inventory::audits.index')->instance()->cityOptions;

    expect(array_keys($options))->toBe([$this->city->id]);
});

test('starting a second overlapping audit shows the refusal and creates nothing', function () {
    auditPageStart($this->city);

    Livewire::actingAs($this->auditor)->test('inventory::audits.index')
        ->call('openStart')
        ->set('startForm.city_id', (string) $this->city->id)
        ->call('startAudit')
        ->assertHasErrors('start')
        ->assertNoRedirect()
        ->assertSee(__('inventory.errors.audit_already_open'));

    expect(Audit::query()->count())->toBe(1);
});

test('the checklist groups assets by holder and the search finds a tag or a serial', function () {
    $zainab = Activity::withoutRecording(fn () => Employee::factory()->create(['city_id' => $this->city->id, 'first_name_en' => 'Zainab', 'last_name_en' => 'Quartzman']));
    $held = auditPageAsset($this->city, ['asset_tag' => 'TST-LAP-0001', 'category_id' => $this->category->id, 'serial_number' => 'SERIAL-AAA-111'])->fresh();
    Activity::withoutRecording(fn () => Asset::query()->whereKey($held->id)->update(['status' => AssetStatus::InUse->value, 'holder_type' => 'employee', 'employee_id' => $zainab->id]));
    auditPageAsset($this->city, ['asset_tag' => 'TST-LAP-0002', 'category_id' => $this->category->id, 'serial_number' => 'SERIAL-BBB-222']);
    $audit = auditPageStart($this->city);

    Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id])
        ->assertOk()
        ->assertSee('Zainab Quartzman')
        ->assertSee('TST-LAP-0001')
        ->assertSee('TST-LAP-0002')
        ->set('search', 'BBB-222')
        ->assertSee('TST-LAP-0002')
        ->assertDontSee('TST-LAP-0001')
        ->set('search', 'LAP-0001')
        ->assertSee('TST-LAP-0001')
        ->assertDontSee('TST-LAP-0002');
});

test('a row is saved by one renderless call that stores the result, the note and who checked', function () {
    $asset = auditPageAsset($this->city);
    $audit = auditPageStart($this->city);

    $component = Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id]);

    $component->call('record', $asset->id, 'missing', '');

    // Renderless: the answer carries no HTML.
    expect(data_get($component->effects, 'html'))->toBeNull();

    $queries = auditPageQueries(fn () => $component->call('record', $asset->id, 'damaged', ' screen cracked '));

    $component->assertReturned(fn (array $outcome): bool => $outcome['ok'] === true && $outcome['recorded'] === 1 && $outcome['total'] === 1);

    $item = auditPageItem($audit, $asset);

    expect($item->result)->toBe(AuditResult::Damaged)
        ->and($item->note)->toBe('screen cracked')
        ->and($item->checked_by)->toBe($this->auditor->id)
        ->and($item->checked_at)->not->toBeNull()
        ->and(count($queries))->toBeLessThanOrEqual(25)
        ->and(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'inner join `inventory_assets`') || str_contains($sql, 'category'))->count())->toBe(0);

    // The last write wins.
    $component->call('record', $asset->id, 'found', '');

    expect(auditPageItem($audit, $asset)->result)->toBe(AuditResult::Found)
        ->and(auditPageItem($audit, $asset)->note)->toBeNull();
});

test('recording an asset that is not on this audit is refused and writes nothing', function () {
    $mine = auditPageAsset($this->city);
    $elsewhere = auditPageAsset($this->away);
    $audit = auditPageStart($this->city);
    $awayAudit = auditPageStart($this->away);

    $component = Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id]);

    $component->call('record', $elsewhere->id, 'found', '')
        ->assertReturned(fn (array $outcome): bool => $outcome['ok'] === false && $outcome['message'] === __('inventory.errors.not_on_audit'));

    $component->call('record', 999_999, 'found', '')
        ->assertReturned(fn (array $outcome): bool => $outcome['ok'] === false);

    $component->call('record', $mine->id, 'stolen', '')
        ->assertReturned(fn (array $outcome): bool => $outcome['ok'] === false);

    expect(auditPageItem($awayAudit, $elsewhere)->result)->toBeNull()
        ->and(auditPageItem($audit, $mine)->result)->toBeNull();
});

test('a user may not open another city audit through the component', function () {
    $theirs = auditPageStart($this->away);

    Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $theirs->id])->assertNotFound();
});

test('a user who lost inventory.audit cannot record', function () {
    $asset = auditPageAsset($this->city);
    $audit = auditPageStart($this->city);

    $component = Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id]);

    $this->auditor->permissions()->detach();
    $this->auditor->unsetRelation('permissions');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $component->call('record', $asset->id, 'found', '')->assertNotFound();

    expect(auditPageItem($audit, $asset)->result)->toBeNull();
});

test('an asset found off the list is added through the page with a note, and does not move', function () {
    $stray = auditPageAsset($this->city, ['asset_tag' => 'TST-ODD-0001']);
    $audit = auditPageStart($this->city, $this->center);

    expect($audit->items()->where('asset_id', $stray->id)->exists())->toBeFalse();

    Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id])
        ->call('openAdd')
        ->assertSet('showAddModal', true)
        ->assertSeeHtml('data-test="add-submit"')
        ->set('addSearch', 'ODD-0001')
        ->assertSee('TST-ODD-0001')
        ->call('chooseAsset', $stray->id)
        ->set('addNote', 'in the manager room')
        ->call('addAsset')
        ->assertHasNoErrors()
        ->assertSet('showAddModal', false);

    $item = auditPageItem($audit, $stray);

    expect($item->is_added)->toBeTrue()
        ->and($item->result)->toBe(AuditResult::Found)
        ->and($item->note)->toBe('in the manager room')
        ->and($stray->fresh()->center_id)->toBeNull()
        ->and(AuditSummary::of($audit)['discrepancies'])->toBe(1);
});

test('an asset outside the viewer scope is neither offered nor added', function () {
    $foreign = auditPageAsset($this->away, ['asset_tag' => 'TST-FAR-0001']);
    $audit = auditPageStart($this->city);

    $component = Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id])
        ->call('openAdd')
        ->set('addSearch', 'FAR-0001')
        ->assertDontSee('TST-FAR-0001')
        ->call('chooseAsset', $foreign->id)
        ->assertSet('addAssetId', null)
        ->call('addAsset')
        ->assertSee(__('inventory.errors.audit_asset_unavailable'));

    expect($audit->items()->count())->toBe(0);

    // The action refuses it too, whatever the page offers.
    $this->actingAs($this->auditor);
    expect(fn () => app(AddAuditItem::class)->handle($audit, $foreign->id))->toThrow(InvalidAssetState::class);
});

test('an asset already on the list is not offered for adding', function () {
    $listed = auditPageAsset($this->city, ['asset_tag' => 'TST-LST-0001']);
    $audit = auditPageStart($this->city);

    Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id])
        ->call('openAdd')
        ->set('addSearch', 'LST-0001')
        ->assertDontSeeHtml('data-test="add-result-'.$listed->id.'"');
});

test('closing with unrecorded items needs the confirmation and says how many', function () {
    $first = auditPageAsset($this->city);
    $second = auditPageAsset($this->city);
    $third = auditPageAsset($this->city);
    $audit = auditPageStart($this->city);
    Activity::withoutRecording(fn () => app(RecordAuditItem::class)->handle($audit, $first->id, AuditResult::Found));

    $this->actingAs($this->auditor);

    $component = Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id])
        ->call('openClose')
        ->assertSet('showCloseModal', true)
        ->assertSeeHtml('data-test="close-submit"')
        ->assertSee(trans_choice('inventory.audits.close.unrecorded', 2, ['count' => 2]))
        ->call('closeAudit')
        ->assertHasErrors('markRestMissing');

    expect($audit->fresh()->isOpen())->toBeTrue();

    $component->set('markRestMissing', true)->call('closeAudit')->assertHasNoErrors();

    $closed = $audit->fresh();

    expect($closed->isOpen())->toBeFalse()
        ->and($closed->closed_by)->toBe($this->auditor->id)
        ->and(auditPageItem($audit, $second)->result)->toBe(AuditResult::Missing)
        ->and($second->fresh()->status)->toBe(AssetStatus::Missing)
        ->and($third->fresh()->status)->toBe(AssetStatus::Missing)
        ->and($first->fresh()->last_verified_at)->not->toBeNull();
});

test('closing an audit with every item recorded needs no confirmation', function () {
    $asset = auditPageAsset($this->city);
    $audit = auditPageStart($this->city);
    Activity::withoutRecording(fn () => app(RecordAuditItem::class)->handle($audit, $asset->id, AuditResult::Found));
    $this->actingAs($this->auditor);

    Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id])
        ->call('openClose')
        ->assertDontSeeHtml('data-test="confirm-rest-missing"')
        ->call('closeAudit')
        ->assertHasNoErrors();

    expect($audit->fresh()->isOpen())->toBeFalse();
});

test('an open audit shows the record buttons and a closed one shows none', function () {
    $asset = auditPageAsset($this->city);
    $audit = auditPageStart($this->city);

    Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id])
        ->assertSeeHtml('data-test="record-found"')
        ->assertSeeHtml('data-test="record-missing"')
        ->assertSeeHtml('data-test="record-damaged"')
        ->assertSeeHtml('data-test="close-audit"')
        ->assertSeeHtml('data-test="add-found"');

    $this->actingAs($this->auditor);
    Activity::withoutRecording(function () use ($audit, $asset): void {
        app(RecordAuditItem::class)->handle($audit, $asset->id, AuditResult::Found);
        app(CloseAudit::class)->handle($audit);
    });

    $closed = Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id])
        ->assertDontSeeHtml('data-test="record-found"')
        ->assertDontSeeHtml('data-test="record-missing"')
        ->assertDontSeeHtml('data-test="record-damaged"')
        ->assertDontSeeHtml('data-test="close-audit"')
        ->assertDontSeeHtml('data-test="add-found"')
        ->assertSeeHtml('data-test="audit-summary"');

    $closed->call('record', $asset->id, 'missing', '')
        ->assertReturned(fn (array $outcome): bool => $outcome['ok'] === false && $outcome['message'] === __('inventory.errors.audit_closed'));

    expect(auditPageItem($audit, $asset)->result)->toBe(AuditResult::Found);
});

test('a closed audit shows its summary and lists the discrepancies', function () {
    $listed = auditPageAsset($this->city, ['asset_tag' => 'TST-OK-0001']);
    $missing = auditPageAsset($this->city, ['asset_tag' => 'TST-GONE-0001']);
    $damaged = auditPageAsset($this->city, ['asset_tag' => 'TST-HURT-0001']);
    $stray = auditPageAsset($this->city, ['asset_tag' => 'TST-STRAY-0001', 'center_id' => null]);
    $audit = auditPageStart($this->city);
    $this->actingAs($this->auditor);

    Activity::withoutRecording(function () use ($audit, $listed, $missing, $damaged): void {
        app(RecordAuditItem::class)->handle($audit, $listed->id, AuditResult::Found);
        app(RecordAuditItem::class)->handle($audit, $missing->id, AuditResult::Missing);
        app(RecordAuditItem::class)->handle($audit, $damaged->id, AuditResult::Damaged);
    });

    // A found asset registered in another city is a discrepancy; so is one added off the list.
    $visitor = auditPageAsset($this->away, ['asset_tag' => 'TST-VISIT-0001']);
    $this->auditor->givePermissionTo(Permission::findOrCreate('inventory.view-all', 'web'));
    Activity::withoutRecording(function () use ($audit, $visitor): void {
        app(AddAuditItem::class)->handle($audit, $visitor->id, 'came with the trainer');
        app(CloseAudit::class)->handle($audit, true);
    });

    $summary = AuditSummary::of($audit);

    expect($summary['found'])->toBe(2)->and($summary['missing'])->toBe(2)->and($summary['damaged'])->toBe(1)->and($summary['discrepancies'])->toBe(1);

    $discrepancies = AuditSummary::discrepancies($audit)->get();

    // The list and the count use one condition.
    expect($discrepancies)->toHaveCount($summary['discrepancies'])
        ->and($discrepancies->first()->asset_id)->toBe($visitor->id);

    Livewire::actingAs($this->auditor)->test('inventory::audits.show', ['audit' => $audit->id])
        ->assertSeeHtml('data-test="audit-summary"')
        ->assertSeeHtml('data-test="discrepancy-list"')
        ->assertSee('TST-VISIT-0001')
        ->assertSee('came with the trainer');
});

test('the show page reads a flat number of queries with 300 items', function () {
    $employees = Activity::withoutRecording(fn () => Employee::factory()->count(6)->create(['city_id' => $this->city->id]));
    $mixed = function (City $city, int $count) use ($employees): void {
        Activity::withoutRecording(function () use ($city, $count, $employees): void {
            Asset::factory()->forCity($city)->count($count)->sequence(
                ...$employees->map(fn (Employee $employee): array => ['status' => AssetStatus::InUse, 'holder_type' => 'employee', 'employee_id' => $employee->id])->all(),
                ...[['status' => AssetStatus::InStock]],
            )->create(['category_id' => $this->category->id]);
        });
    };

    $viewer = auditPageUser($this->city, ['inventory.audit', 'inventory.view-all']);

    $mixed($this->away, 14);
    $smallAudit = auditPageStart($this->away);
    Livewire::actingAs($viewer)->test('inventory::audits.show', ['audit' => $smallAudit->id]);
    $smallCount = count(auditPageQueries(fn () => Livewire::actingAs($viewer)->test('inventory::audits.show', ['audit' => $smallAudit->id])));

    $mixed($this->city, 300);
    $big = auditPageStart($this->city);

    expect($big->items()->count())->toBe(300);

    Livewire::actingAs($viewer)->test('inventory::audits.show', ['audit' => $big->id]);
    $bigCount = count(auditPageQueries(fn () => Livewire::actingAs($viewer)->test('inventory::audits.show', ['audit' => $big->id])));

    expect($bigCount)->toBe($smallCount)->and($bigCount)->toBeLessThanOrEqual(30);

    // The checklist is paged: one page is far fewer than 300 rows.
    $rows = Livewire::actingAs($viewer)->test('inventory::audits.show', ['audit' => $big->id])->instance()->items;

    expect($rows->total())->toBe(300)->and($rows->count())->toBeLessThanOrEqual(60);
});

test('the CSV lists every item with its result, who checked, and whether it is a discrepancy', function () {
    $found = auditPageAsset($this->city, ['asset_tag' => 'TST-CSV-0001', 'category_id' => $this->category->id, 'brand' => 'Acme', 'model' => 'Lap 5']);
    auditPageAsset($this->city, ['asset_tag' => 'TST-CSV-0002', 'category_id' => $this->category->id]);
    $audit = auditPageStart($this->city);
    $this->actingAs($this->auditor);
    Activity::withoutRecording(fn () => app(RecordAuditItem::class)->handle($audit, $found->id, AuditResult::Found, 'on the shelf'));

    $response = $this->get(route('inventory.audits.export', $audit))->assertOk();
    $csv = $response->streamedContent();

    expect($response->headers->get('Content-Type'))->toContain('text/csv');

    $lines = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), array_values(array_filter(explode("\n", ltrim($csv, "\xEF\xBB\xBF")), fn (string $line): bool => trim($line) !== '')));
    $headings = array_shift($lines);
    $rows = collect($lines)->map(fn (array $line): array => array_combine($headings, $line))->keyBy(fn (array $row): string => $row[__('inventory.audits.export.tag')]);

    expect($headings)->toBe([
        __('inventory.audits.export.tag'), __('inventory.audits.export.category'), __('inventory.audits.export.name'),
        __('inventory.audits.export.result'), __('inventory.audits.export.note'), __('inventory.audits.export.checked_by'),
        __('inventory.audits.export.checked_at'), __('inventory.audits.export.discrepancy'),
    ])
        ->and($rows)->toHaveCount(2)
        ->and($rows['TST-CSV-0001'][__('inventory.audits.export.result')])->toBe(AuditResult::Found->label())
        ->and($rows['TST-CSV-0001'][__('inventory.audits.export.note')])->toBe('on the shelf')
        ->and($rows['TST-CSV-0001'][__('inventory.audits.export.name')])->toBe('Acme Lap 5')
        ->and($rows['TST-CSV-0001'][__('inventory.audits.export.checked_by')])->not->toBe('')
        ->and($rows['TST-CSV-0001'][__('inventory.audits.export.discrepancy')])->toBe(__('common.no'))
        ->and($rows['TST-CSV-0002'][__('inventory.audits.export.result')])->toBe(__('inventory.audits.export.not_checked'))
        ->and($rows['TST-CSV-0002'][__('inventory.audits.export.checked_by')])->toBe('');
});

test('the CSV never lets a note or a name run as a formula', function () {
    $asset = auditPageAsset($this->city, ['asset_tag' => 'TST-INJ-0001', 'category_id' => $this->category->id, 'brand' => '=cmd|calc', 'model' => 'x']);
    $audit = auditPageStart($this->city);
    $this->actingAs($this->auditor);
    Activity::withoutRecording(fn () => app(RecordAuditItem::class)->handle($audit, $asset->id, AuditResult::Damaged, '=HYPERLINK("http://example.test","click")'));

    $csv = $this->get(route('inventory.audits.export', $audit))->streamedContent();

    expect($csv)->toContain("'=HYPERLINK")
        ->and($csv)->toContain("'=cmd|calc x")
        ->and($csv)->not->toContain(',=HYPERLINK')
        ->and($csv)->not->toContain(',=cmd');
});

test('the discrepancy flag of an export row follows the same rule as the count', function () {
    $visitor = auditPageAsset($this->away, ['asset_tag' => 'TST-VIS-0001', 'category_id' => $this->category->id]);
    $own = auditPageAsset($this->city, ['asset_tag' => 'TST-OWN-0001', 'category_id' => $this->category->id]);
    $audit = auditPageStart($this->city);
    $everywhere = auditPageUser($this->city, ['inventory.audit', 'inventory.view-all']);
    $this->actingAs($everywhere);
    Activity::withoutRecording(function () use ($audit, $visitor, $own): void {
        app(AddAuditItem::class)->handle($audit, $visitor->id, 'borrowed');
        app(RecordAuditItem::class)->handle($audit, $own->id, AuditResult::Found);
    });

    $flagged = AuditSummary::items($audit)->get()->filter(fn ($item): bool => (bool) $item->is_discrepancy)->pluck('asset_id')->all();

    expect($flagged)->toBe([$visitor->id])->and(AuditSummary::of($audit)['discrepancies'])->toBe(1);
});

test('the Stock-take link is on the Desk for an auditor and not for someone without inventory.audit', function () {
    $destinations = app(Destinations::class);

    expect($destinations->allows($this->auditor, 'inventory.audits.index'))->toBeTrue()
        ->and(collect($destinations->sidebarFor($this->auditor))->flatMap(fn (array $group): array => $group['items'])->pluck('route')->all())->toContain('inventory.audits.index');

    $reader = auditPageUser($this->city, ['inventory.view-city']);

    expect($destinations->allows($reader, 'inventory.audits.index'))->toBeFalse();
});
