<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Actions\Custody\AcknowledgeCustody;
use Modules\Inventory\Actions\Custody\AssignAsset;
use Modules\Inventory\Actions\Custody\ReturnAsset;
use Modules\Inventory\Enums\AssetCondition;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/*
| The custody controls on the asset show page (I07, build order 3 and 4):
| assign, return, report and confirm receipt, each shown per ability and per
| status; writes go through the Actions; a refused state is an error on the
| form, never a 500; another city's asset can be neither opened nor acted on;
| the custody tab reads a flat number of queries.
*/

/**
 * A user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function custodyUiUser(City $city, array $permissions, ?Employee $employee = null): User
{
    return Activity::withoutRecording(function () use ($city, $permissions, $employee): User {
        $employee ??= Employee::factory()->create(['city_id' => $city->id]);
        $user = User::factory()->create(['employee_id' => $employee->id]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

/**
 * Hand $asset over as $actor through the Action, without logging the fixture.
 */
function custodyUiHandOver(User $actor, Asset $asset, HolderType $type, int $holderId): Custody
{
    test()->actingAs($actor);

    return Activity::withoutRecording(fn (): Custody => app(AssignAsset::class)->handle($asset, $type, $holderId, AssetCondition::Good));
}

function custodyUiPage(User $user, Asset $asset, string $tab = 'details'): mixed
{
    return Livewire::withQueryParams(['tab' => $tab])->actingAs($user)->test('inventory::assets.show', ['asset' => $asset->id]);
}

beforeEach(function () {
    [$this->home, $this->away, $this->homeCenter, $this->asset, $this->holder] = Activity::withoutRecording(function (): array {
        $home = City::factory()->create();
        $homeCenter = Center::factory()->create(['city_id' => $home->id, 'name_en' => 'Registered Center', 'name_ar' => 'المركز المسجّل']);

        return [
            $home,
            City::factory()->create(),
            $homeCenter,
            Asset::factory()->forCity($home)->inStock()->create(['center_id' => $homeCenter->id, 'condition' => AssetCondition::Good]),
            Employee::factory()->create(['city_id' => $home->id, 'first_name_en' => 'Rami', 'last_name_en' => 'Haddad']),
        ];
    });

    $this->it = custodyUiUser($this->home, ['inventory.view-city', 'inventory.assign']);
    $this->viewer = custodyUiUser($this->home, ['inventory.view-city']);
    $this->holderUser = custodyUiUser($this->home, ['inventory.view-own'], $this->holder);
});

test('assign shows only for an asset in stock, to a user who may assign', function () {
    custodyUiPage($this->it, $this->asset)
        ->assertSeeHtml('data-test="assign-asset"')
        ->assertDontSeeHtml('data-test="return-asset"');

    custodyUiPage($this->viewer, $this->asset)
        ->assertDontSeeHtml('data-test="assign-asset"')
        ->assertDontSeeHtml('data-test="report-problem"');

    $broken = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->home)->broken()->create());

    custodyUiPage($this->it, $broken)->assertDontSeeHtml('data-test="assign-asset"');
});

test('return shows only while the asset has an open custody', function () {
    custodyUiHandOver($this->it, $this->asset, HolderType::Employee, $this->holder->id);

    custodyUiPage($this->it, $this->asset)
        ->assertSeeHtml('data-test="return-asset"')
        ->assertDontSeeHtml('data-test="assign-asset"');

    custodyUiPage($this->viewer, $this->asset)->assertDontSeeHtml('data-test="return-asset"');
});

test('report offers only the moves allowed from the status, and putting back needs assign', function (AssetStatus $status, bool $problem, bool $restore) {
    $asset = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->home)->inStock()->create(['status' => $status]));

    $page = custodyUiPage($this->it, $asset);

    $problem ? $page->assertSeeHtml('data-test="report-problem"') : $page->assertDontSeeHtml('data-test="report-problem"');
    $restore ? $page->assertSeeHtml('data-test="report-restore"') : $page->assertDontSeeHtml('data-test="report-restore"');
})->with([
    'in stock' => [AssetStatus::InStock, true, false],
    'broken' => [AssetStatus::Broken, true, true],
    'missing' => [AssetStatus::Missing, false, true],
]);

test('a sold or disposed asset offers no custody entry at all', function (AssetStatus $status) {
    $asset = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->home)->inStock()->create(['status' => $status]));

    custodyUiPage($this->it, $asset)
        ->assertDontSeeHtml('data-test="assign-asset"')
        ->assertDontSeeHtml('data-test="return-asset"')
        ->assertDontSeeHtml('data-test="report-problem"')
        ->assertDontSeeHtml('data-test="report-restore"');
})->with([AssetStatus::Sold, AssetStatus::Disposed]);

test('a view-own holder sees only report a problem, never put back', function () {
    custodyUiHandOver($this->it, $this->asset, HolderType::Employee, $this->holder->id);

    custodyUiPage($this->holderUser, $this->asset)
        ->assertSeeHtml('data-test="report-problem"')
        ->assertDontSeeHtml('data-test="report-restore"')
        ->assertDontSeeHtml('data-test="assign-asset"')
        ->assertDontSeeHtml('data-test="return-asset"');

    Activity::withoutRecording(fn () => Asset::query()->whereKey($this->asset->id)->update(['status' => AssetStatus::Broken->value]));

    custodyUiPage($this->holderUser, $this->asset)
        ->assertSeeHtml('data-test="report-problem"')
        ->assertDontSeeHtml('data-test="report-restore"')
        ->call('openReport', AssetStatus::InStock->value)
        ->assertSet('showReportModal', false);
});

test('an asset is handed to an employee found by the server-side search', function () {
    custodyUiPage($this->it, $this->asset)
        ->call('openAssign')
        ->assertSet('showAssignModal', true)
        ->set('assignForm.holder_type', HolderType::Employee->value)
        ->set('holderSearch', 'Rami')
        ->assertSeeHtml('data-test="holder-option-'.$this->holder->id.'"')
        ->call('chooseEmployee', $this->holder->id)
        ->assertSet('assignForm.holder_id', (string) $this->holder->id)
        ->set('assignForm.condition', AssetCondition::Fair->value)
        ->set('assignForm.notes', 'With charger')
        ->call('assignAsset')
        ->assertHasNoErrors()
        ->assertSet('showAssignModal', false)
        ->assertSeeHtml('data-test="return-asset"')
        ->assertSee('Rami Haddad');

    $custody = Custody::query()->where('asset_id', $this->asset->id)->sole();

    expect($custody->employee_id)->toBe($this->holder->id)
        ->and($custody->condition_out)->toBe(AssetCondition::Fair)
        ->and($custody->notes)->toBe('With charger')
        ->and($custody->handed_by)->toBe($this->it->id)
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InUse);
});

test('an asset handed to a center names the holding center, not the registered one', function () {
    $holding = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->home->id, 'name_en' => 'Holding Center', 'name_ar' => 'المركز الحامل']));

    custodyUiPage($this->it, $this->asset)
        ->call('openAssign')
        ->set('assignForm.holder_type', HolderType::Center->value)
        ->set('assignForm.holder_id', (string) $holding->id)
        ->set('assignForm.condition', AssetCondition::Good->value)
        ->call('assignAsset')
        ->assertHasNoErrors()
        ->assertSet('showAssignModal', false);

    expect($this->asset->fresh()->center_id)->toBe($this->homeCenter->id);

    custodyUiPage($this->it, $this->asset, 'custody')
        ->assertSeeHtmlInOrder(['data-test="header-holder"', 'Holding Center'])
        ->assertSeeHtml('data-test="asset-custody"');

    $this->actingAs($this->it)->get(route('inventory.assets.index'))->assertOk()->assertSee('Holding Center');
});

test('the employee search lists only active employees the actor may hand this asset to', function () {
    [$inactive, $foreign] = Activity::withoutRecording(fn (): array => [
        Employee::factory()->inactive()->create(['city_id' => $this->home->id, 'first_name_en' => 'Rami', 'last_name_en' => 'Gone']),
        Employee::factory()->create(['city_id' => $this->away->id, 'first_name_en' => 'Rami', 'last_name_en' => 'Away']),
    ]);

    $page = custodyUiPage($this->it, $this->asset)
        ->call('openAssign')
        ->set('holderSearch', 'Rami')
        ->assertSeeHtml('data-test="holder-option-'.$this->holder->id.'"')
        ->assertDontSeeHtml('data-test="holder-option-'.$inactive->id.'"')
        ->assertDontSeeHtml('data-test="holder-option-'.$foreign->id.'"');

    $page->set('assignForm.holder_id', (string) $foreign->id)
        ->set('assignForm.condition', AssetCondition::Good->value)
        ->call('assignAsset')
        ->assertHasErrors(['assignForm.holder_id']);

    expect(Custody::query()->where('asset_id', $this->asset->id)->exists())->toBeFalse();

    $admin = custodyUiUser($this->home, ['inventory.view-all', 'inventory.assign']);

    custodyUiPage($admin, $this->asset)
        ->call('openAssign')
        ->set('holderSearch', 'Rami')
        ->assertSeeHtml('data-test="holder-option-'.$foreign->id.'"')
        ->assertDontSeeHtml('data-test="holder-option-'.$inactive->id.'"');
});

test('an asset is handed to a department', function () {
    $department = Activity::withoutRecording(fn () => Department::factory()->create());

    custodyUiPage($this->it, $this->asset)
        ->call('openAssign')
        ->set('assignForm.holder_type', HolderType::Department->value)
        ->set('assignForm.holder_id', (string) $department->id)
        ->set('assignForm.condition', AssetCondition::Good->value)
        ->call('assignAsset')
        ->assertHasNoErrors();

    expect($this->asset->fresh()->department_id)->toBe($department->id);
});

test('an asset comes back in stock, or broken when it came back poor and is marked so', function () {
    custodyUiHandOver($this->it, $this->asset, HolderType::Employee, $this->holder->id);

    custodyUiPage($this->it, $this->asset)
        ->call('openReturn')
        ->assertSet('showReturnModal', true)
        ->set('returnForm.condition', AssetCondition::Fair->value)
        ->set('returnForm.notes', 'Scratched lid')
        ->call('returnAsset')
        ->assertHasNoErrors()
        ->assertSet('showReturnModal', false)
        ->assertSeeHtml('data-test="assign-asset"');

    expect($this->asset->fresh()->status)->toBe(AssetStatus::InStock)
        ->and(Custody::query()->where('asset_id', $this->asset->id)->sole()->condition_in)->toBe(AssetCondition::Fair);

    custodyUiHandOver($this->it, $this->asset->fresh(), HolderType::Employee, $this->holder->id);

    custodyUiPage($this->it, $this->asset)
        ->call('openReturn')
        ->set('returnForm.condition', AssetCondition::Poor->value)
        ->set('returnForm.mark_broken', true)
        ->call('returnAsset')
        ->assertHasNoErrors();

    expect($this->asset->fresh()->status)->toBe(AssetStatus::Broken);
});

test('mark as broken is refused unless the asset came back poor', function () {
    $custody = custodyUiHandOver($this->it, $this->asset, HolderType::Employee, $this->holder->id);

    custodyUiPage($this->it, $this->asset)
        ->call('openReturn')
        ->set('returnForm.condition', AssetCondition::Good->value)
        ->set('returnForm.mark_broken', true)
        ->call('returnAsset')
        ->assertHasErrors(['returnForm.mark_broken'])
        ->assertSet('showReturnModal', true);

    expect($custody->fresh()->isOpen())->toBeTrue();
});

test('a problem is reported through the report modal', function () {
    custodyUiPage($this->it, $this->asset)
        ->call('openReport', AssetStatus::Broken->value)
        ->assertSet('showReportModal', true)
        ->assertSet('reportForm.target', AssetStatus::Broken->value)
        ->set('reportForm.note', 'Screen cracked')
        ->call('reportCondition')
        ->assertHasNoErrors()
        ->assertSet('showReportModal', false);

    expect($this->asset->fresh()->status)->toBe(AssetStatus::Broken);
});

test('a holder cannot submit a put-back target they are not offered', function () {
    custodyUiHandOver($this->it, $this->asset, HolderType::Employee, $this->holder->id);
    Activity::withoutRecording(fn () => Asset::query()->whereKey($this->asset->id)->update(['status' => AssetStatus::Broken->value]));

    custodyUiPage($this->holderUser, $this->asset)
        ->call('openReport', AssetStatus::Missing->value)
        ->set('reportForm.target', AssetStatus::InStock->value)
        ->call('reportCondition')
        ->assertHasErrors(['reportForm.target']);

    expect($this->asset->fresh()->status)->toBe(AssetStatus::Broken);
});

test('confirm receipt shows and works only for whoever CustodyPolicy allows', function () {
    $custody = custodyUiHandOver($this->it, $this->asset, HolderType::Employee, $this->holder->id);

    custodyUiPage($this->it, $this->asset, 'custody')->assertDontSeeHtml('data-test="confirm-receipt"');
    custodyUiPage($this->it, $this->asset, 'custody')->call('acknowledgeReceipt')->assertForbidden();

    custodyUiPage($this->holderUser, $this->asset, 'custody')
        ->assertSeeHtml('data-test="confirm-receipt"')
        ->call('acknowledgeReceipt')
        ->assertHasNoErrors()
        ->assertDontSeeHtml('data-test="confirm-receipt"');

    expect($custody->fresh()->acknowledged_by)->toBe($this->holderUser->id);
});

test('IT confirms receipt of a center custody', function () {
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->home->id]));
    $custody = custodyUiHandOver($this->it, $this->asset, HolderType::Center, $center->id);

    custodyUiPage($this->it, $this->asset, 'custody')
        ->assertSeeHtml('data-test="confirm-receipt"')
        ->call('acknowledgeReceipt');

    expect($custody->fresh()->isAcknowledged())->toBeTrue();
});

test('an asset handed over by someone else meanwhile shows the refusal instead of failing', function () {
    $page = custodyUiPage($this->it, $this->asset)
        ->call('openAssign')
        ->set('assignForm.holder_type', HolderType::Employee->value)
        ->set('assignForm.holder_id', (string) $this->holder->id)
        ->set('assignForm.condition', AssetCondition::Good->value);

    $colleague = custodyUiUser($this->home, ['inventory.view-city', 'inventory.assign']);
    custodyUiHandOver($colleague, $this->asset, HolderType::Employee, $this->holder->id);
    $this->actingAs($this->it);

    $page->call('assignAsset')
        ->assertHasErrors(['assign'])
        ->assertSee(__('inventory.errors.not_assignable'))
        ->assertSet('showAssignModal', true);

    expect(Custody::query()->where('asset_id', $this->asset->id)->count())->toBe(1);
});

test('another city\'s asset can be neither opened nor acted on, and the id cannot be swapped', function () {
    $outsider = custodyUiUser($this->away, ['inventory.view-city', 'inventory.assign']);

    Livewire::actingAs($outsider)->test('inventory::assets.show', ['asset' => $this->asset->id])->assertNotFound();

    $foreign = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->away)->inStock()->create());

    expect(fn () => custodyUiPage($this->it, $this->asset)->set('assetId', $foreign->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // The asset leaves the user's cities after the page was opened: every action is a 404.
    $fresh = fn () => custodyUiPage($this->it, $this->asset);
    $pages = [$fresh(), $fresh(), $fresh(), $fresh()];
    Activity::withoutRecording(fn () => DB::table('inventory_assets')->where('id', $this->asset->id)->update(['city_id' => $this->away->id]));

    $pages[0]->call('openAssign')->assertNotFound();
    $pages[1]->call('assignAsset')->assertNotFound();
    $pages[2]->call('reportCondition')->assertNotFound();
    $pages[3]->call('acknowledgeReceipt')->assertNotFound();

    expect(Custody::query()->where('asset_id', $this->asset->id)->exists())->toBeFalse()
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('a viewer who may not assign is refused by every custody method', function (string $method, array $parameters) {
    custodyUiPage($this->viewer, $this->asset)->call($method, ...$parameters)->assertForbidden();

    expect(Custody::query()->where('asset_id', $this->asset->id)->exists())->toBeFalse()
        ->and($this->asset->fresh()->status)->toBe(AssetStatus::InStock);
})->with([
    'open assign' => ['openAssign', []],
    'assign' => ['assignAsset', []],
    'open return' => ['openReturn', []],
    'return' => ['returnAsset', []],
    'open report' => ['openReport', ['broken']],
    'report' => ['reportCondition', []],
]);

test('a viewer who forces the assign dialog open is offered nobody to pick', function () {
    custodyUiPage($this->viewer, $this->asset)
        ->set('showAssignModal', true)
        ->set('holderSearch', 'Rami')
        ->set('assignForm.holder_id', (string) $this->holder->id)
        ->assertDontSeeHtml('data-test="holder-option-'.$this->holder->id.'"')
        ->assertDontSeeHtml('data-test="holder-chosen"')
        ->set('assignForm.holder_type', HolderType::Center->value)
        ->assertDontSeeHtml('<option value="'.$this->homeCenter->id.'">');
});

test('the custody tab lists the history newest first, with who handed, confirmed and received', function () {
    $first = custodyUiHandOver($this->it, $this->asset, HolderType::Employee, $this->holder->id);
    Activity::withoutRecording(fn () => app(ReturnAsset::class)->handle($first, AssetCondition::Fair, 'Back from field'));
    $center = Activity::withoutRecording(fn () => Center::factory()->create(['city_id' => $this->home->id, 'name_en' => 'Holding Center']));
    custodyUiHandOver($this->it, $this->asset->fresh(), HolderType::Center, $center->id);

    custodyUiPage($this->viewer, $this->asset, 'custody')
        ->assertSeeInOrder(['Holding Center', 'Rami Haddad'])
        ->assertSee('Back from field')
        ->assertSee(AssetCondition::Fair->label())
        ->assertDontSeeHtml('data-test="custody-empty"');

    $empty = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->home)->inStock()->create());

    custodyUiPage($this->viewer, $empty, 'custody')->assertSeeHtml('data-test="custody-empty"');
});

test('the custody tab reads the same number of queries for one hand-over and for several', function () {
    $countQueries = function (): int {
        // Warm the remembered lookups so only the page's own queries are counted.
        custodyUiPage($this->it, $this->asset, 'custody');

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        custodyUiPage($this->it, $this->asset, 'custody')->assertOk();

        return $queries;
    };

    $handOver = function (): void {
        $custody = custodyUiHandOver($this->it, $this->asset->fresh(), HolderType::Employee, $this->holder->id);
        $this->actingAs($this->holderUser);
        Activity::withoutRecording(fn () => app(AcknowledgeCustody::class)->handle($custody));
        $this->actingAs($this->it);
        Activity::withoutRecording(fn () => app(ReturnAsset::class)->handle($custody, AssetCondition::Good));
    };

    $handOver();
    $one = $countQueries();

    $handOver();
    $handOver();
    $handOver();

    expect(Custody::query()->where('asset_id', $this->asset->id)->count())->toBe(4)
        ->and($countQueries())->toBe($one);
});
