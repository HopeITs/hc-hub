<?php

use App\Models\Activity;
use App\Models\Permission;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
use Modules\Inventory\Actions\Assets\CreateAsset;
use Modules\Inventory\Actions\Assets\ReportAssetCondition;
use Modules\Inventory\Actions\Audits\CloseAudit;
use Modules\Inventory\Actions\Audits\RecordAuditItem;
use Modules\Inventory\Actions\Audits\StartAudit;
use Modules\Inventory\Enums\AssetStatus;
use Modules\Inventory\Enums\AuditResult;
use Modules\Inventory\Exceptions\InvalidAssetState;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\AuditItem;
use Modules\Inventory\Models\Category;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Transfer;

/*
| I19 review: each test proves one finding (it fails on this branch).
*/

/**
 * @param  list<string>  $permissions
 */
function i19User(City $city, array $permissions): User
{
    return Activity::withoutRecording(function () use ($city, $permissions): User {
        $user = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $city->id])->id]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });
}

function i19WorkerAt(Center $center): Employee
{
    return Activity::withoutRecording(function () use ($center): Employee {
        $employee = Employee::factory()->create(['city_id' => $center->city_id]);

        Contract::factory()
            ->for($employee)
            ->for(Position::factory()->create(['city_id' => $center->city_id, 'center_id' => $center->id, 'max_emp' => 1]))
            ->create(['start_date' => now()->subMonth()->toDateString(), 'end_date' => now()->addMonth()->toDateString(), 'is_active' => true]);

        return $employee;
    });
}

function i19HeldBy(Asset $asset, Employee $employee): void
{
    Activity::withoutRecording(function () use ($asset, $employee): void {
        Asset::query()->whereKey($asset->id)->update(['status' => AssetStatus::InUse->value, 'holder_type' => 'employee', 'employee_id' => $employee->id]);
        Custody::factory()->open()->create(['asset_id' => $asset->id, 'employee_id' => $employee->id]);
    });
}

beforeEach(function () {
    [$this->city, $this->away, $this->center] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create(['code' => 'RVA']);

        return [$city, City::factory()->create(['code' => 'RVB']), Center::factory()->create(['city_id' => $city->id])];
    });
});

it('I19-M1: a center audit closed by an auditor of one city does not change an asset registered in another city', function () {
    $auditor = i19User($this->city, ['inventory.audit', 'inventory.view-city']);
    $worker = i19WorkerAt($this->center);
    $foreign = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->away)->create());
    i19HeldBy($foreign, $worker);

    $this->actingAs($auditor);

    // The auditor has no right in the other city: the register hides the asset from them.
    expect(Asset::query()->visibleTo($auditor)->whereKey($foreign->id)->exists())->toBeFalse();

    $audit = Activity::withoutRecording(fn () => app(StartAudit::class)->handle($this->city, $this->center));

    Activity::withoutRecording(fn () => app(CloseAudit::class)->handle($audit->fresh(), true));

    // Expected: closing this city's audit leaves an asset of another city alone (it lands on the audit and becomes Missing).
    expect($foreign->fresh()->status)->toBe(AssetStatus::InUse);
});

it('I19-m1: an asset that left on a transfer after the audit started is not marked missing at close', function () {
    $auditor = i19User($this->city, ['inventory.audit', 'inventory.view-city']);
    $asset = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->city)->create());

    $this->actingAs($auditor);
    $audit = Activity::withoutRecording(fn () => app(StartAudit::class)->handle($this->city, null));

    Activity::withoutRecording(fn () => Transfer::factory()->inTransit()->holding([$asset])
        ->create(['from_city_id' => $this->city->id, 'to_city_id' => $this->away->id]));

    expect($asset->fresh()->isInTransit())->toBeTrue();

    Activity::withoutRecording(fn () => app(CloseAudit::class)->handle($audit->fresh(), true));

    expect($asset->fresh()->status)->toBe(AssetStatus::InStock);
});

it('I19-m2: recording an in-transit asset on an audit is refused (contract 6.4)', function () {
    $auditor = i19User($this->city, ['inventory.audit', 'inventory.view-city']);
    $asset = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->city)->create());

    $this->actingAs($auditor);
    $audit = Activity::withoutRecording(fn () => app(StartAudit::class)->handle($this->city, null));

    Activity::withoutRecording(fn () => Transfer::factory()->inTransit()->holding([$asset])
        ->create(['from_city_id' => $this->city->id, 'to_city_id' => $this->away->id]));

    expect(fn () => app(RecordAuditItem::class)->handle($audit->fresh(), $asset->id, AuditResult::Found))
        ->toThrow(InvalidAssetState::class);
});

it('I19-m3: reporting the condition of an in-transit asset is refused', function () {
    $manager = i19User($this->city, ['inventory.view-city', 'inventory.manage', 'inventory.assign', 'inventory.transfer']);
    $asset = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->city)->create());

    Activity::withoutRecording(fn () => Transfer::factory()->inTransit()->holding([$asset])
        ->create(['from_city_id' => $this->city->id, 'to_city_id' => $this->away->id]));

    $this->actingAs($manager);

    expect(fn () => app(ReportAssetCondition::class)->handle($asset->fresh(), AssetStatus::Missing, null))
        ->toThrow(InvalidAssetState::class);
});

it('I19-m4: a duplicate serial in a city the user cannot see does not reveal that asset tag', function () {
    $manager = i19User($this->city, ['inventory.view-city', 'inventory.manage']);
    $category = Activity::withoutRecording(fn (): Category => Category::factory()->create());
    $foreign = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->away)->create(['serial_number' => 'REVIEWSN0001', 'category_id' => $category->id]));

    $this->actingAs($manager);

    expect(Asset::query()->visibleTo($manager)->whereKey($foreign->id)->exists())->toBeFalse();

    try {
        Activity::withoutRecording(fn () => app(CreateAsset::class)->handle([
            'category_id' => $category->id,
            'city_id' => $this->city->id,
            'serial_number' => 'reviewsn0001',
            'condition' => 'good',
        ]));
        $message = '';
    } catch (InvalidAssetState $refused) {
        $message = $refused->getMessage();
    }

    expect($message)->not->toBe('')
        ->and($message)->not->toContain($foreign->asset_tag);
});

it('I19-M1: closing skips and counts an item whose asset is outside the closer\'s cities', function () {
    $auditor = i19User($this->city, ['inventory.audit', 'inventory.view-city']);
    $foreign = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->away)->create());

    $this->actingAs($auditor);
    $audit = Activity::withoutRecording(fn () => app(StartAudit::class)->handle($this->city, null));
    Activity::withoutRecording(fn () => AuditItem::query()->create(['audit_id' => $audit->id, 'asset_id' => $foreign->id, 'is_added' => true, 'result' => AuditResult::Missing]));

    $closed = Activity::withoutRecording(fn () => app(CloseAudit::class)->handle($audit->fresh(), true));

    expect($foreign->fresh()->status)->toBe(AssetStatus::InStock)
        ->and($closed->closeOutcome['skipped'])->toBe(1);
});

it('I19-M1: a center audit lists an asset held at the center only when it is registered in the audit\'s city', function () {
    $auditor = i19User($this->city, ['inventory.audit', 'inventory.view-city']);
    $worker = i19WorkerAt($this->center);
    $own = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->city)->create());
    $foreign = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->away)->create());
    i19HeldBy($own, $worker);
    i19HeldBy($foreign, $worker);

    $this->actingAs($auditor);
    $audit = Activity::withoutRecording(fn () => app(StartAudit::class)->handle($this->city, $this->center));

    expect($audit->items()->pluck('asset_id')->all())->toContain($own->id)->not->toContain($foreign->id);
});

it('I19-m4: the tag is named when the user can see the other asset', function () {
    $manager = i19User($this->city, ['inventory.view-city', 'inventory.manage']);
    $category = Activity::withoutRecording(fn (): Category => Category::factory()->create());
    $near = Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($this->city)->create(['serial_number' => 'REVIEWSN0002', 'category_id' => $category->id]));

    $this->actingAs($manager);

    try {
        Activity::withoutRecording(fn () => app(CreateAsset::class)->handle([
            'category_id' => $category->id, 'city_id' => $this->city->id, 'serial_number' => 'REVIEWSN0002', 'condition' => 'good',
        ]));
        $refused = null;
    } catch (InvalidAssetState $refused) {
    }

    expect($refused?->getMessage())->toContain($near->asset_tag)
        ->and($refused->existingAssetId)->toBe($near->id);
});
