<?php

use App\Models\Activity;
use App\Models\Permission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Position;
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
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\AuditSummary;

/*
| Stock-take Actions (I14, contracts §2, §5, §6): StartAudit snapshots the
| expected assets, RecordAuditItem and AddAuditItem write results, CloseAudit
| applies them in one transaction, and a closed audit is immutable.
*/

/**
 * A user whose employee works in $city, holding $permissions.
 *
 * @param  list<string>  $permissions
 */
function auditTestUser(City $city, array $permissions): User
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
function auditTestAsset(City $city, array $attributes = []): Asset
{
    return Activity::withoutRecording(fn (): Asset => Asset::factory()->forCity($city)->create($attributes));
}

/**
 * An employee with a running contract on a position at $center.
 */
function auditTestWorkerAt(Center $center): Employee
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

function auditTestStart(City $city, ?Center $center = null): Audit
{
    return Activity::withoutRecording(fn (): Audit => app(StartAudit::class)->handle($city, $center));
}

/**
 * @return list<int>
 */
function auditTestAssetIds(Audit $audit): array
{
    return $audit->items()->orderBy('asset_id')->pluck('asset_id')->map(fn ($id): int => (int) $id)->all();
}

beforeEach(function () {
    [$this->city, $this->away, $this->center, $this->otherCenter] = Activity::withoutRecording(function (): array {
        $city = City::factory()->create();

        return [
            $city,
            City::factory()->create(),
            Center::factory()->create(['city_id' => $city->id]),
            Center::factory()->create(['city_id' => $city->id]),
        ];
    });

    $this->auditor = auditTestUser($this->city, ['inventory.audit', 'inventory.view-city']);
    $this->actingAs($this->auditor);
});

test('a city audit lists every live asset of the city and nothing else', function () {
    $kept = collect([AssetStatus::InStock, AssetStatus::InUse, AssetStatus::Broken, AssetStatus::Missing])
        ->map(fn (AssetStatus $status): Asset => auditTestAsset($this->city, ['status' => $status]));
    auditTestAsset($this->city, ['status' => AssetStatus::Sold]);
    auditTestAsset($this->city, ['status' => AssetStatus::Disposed]);
    auditTestAsset($this->away);
    Activity::withoutRecording(fn () => auditTestAsset($this->city)->delete());

    $audit = app(StartAudit::class)->handle($this->city, null);

    expect(auditTestAssetIds($audit))->toBe($kept->pluck('id')->sort()->values()->all())
        ->and($audit->items()->whereNotNull('result')->count())->toBe(0)
        ->and($audit->items()->where('is_added', true)->count())->toBe(0)
        ->and($audit->isOpen())->toBeTrue()
        ->and($audit->started_by)->toBe($this->auditor->id);
});

test('a center audit lists the assets of the center and those held by its staff or the center itself', function () {
    $atCenter = auditTestAsset($this->city, ['center_id' => $this->center->id]);
    auditTestAsset($this->city, ['center_id' => $this->otherCenter->id]);
    auditTestAsset($this->city);
    auditTestAsset($this->city, ['center_id' => $this->center->id, 'status' => AssetStatus::Disposed]);

    $worker = auditTestWorkerAt($this->center);
    $heldByStaff = auditTestAsset($this->city, ['center_id' => $this->otherCenter->id])->fresh();
    $outsider = auditTestWorkerAt($this->otherCenter);
    $heldByOutsider = auditTestAsset($this->city, ['center_id' => $this->otherCenter->id]);
    $heldByCenter = auditTestAsset($this->city);

    Activity::withoutRecording(function () use ($heldByStaff, $worker, $heldByOutsider, $outsider, $heldByCenter): void {
        Asset::query()->whereKey($heldByStaff->id)->update(['status' => AssetStatus::InUse->value, 'holder_type' => 'employee', 'employee_id' => $worker->id]);
        Custody::factory()->open()->create(['asset_id' => $heldByStaff->id, 'employee_id' => $worker->id]);
        Custody::factory()->open()->create(['asset_id' => $heldByOutsider->id, 'employee_id' => $outsider->id]);
        Custody::factory()->open()->create(['asset_id' => $heldByCenter->id, 'holder_type' => 'center', 'employee_id' => null, 'center_id' => $this->center->id]);
    });

    $audit = app(StartAudit::class)->handle($this->city, $this->center);

    expect(auditTestAssetIds($audit))->toBe(collect([$atCenter->id, $heldByStaff->id, $heldByCenter->id])->sort()->values()->all())
        ->and($audit->center_id)->toBe($this->center->id);
});

test('starting an audit logs one started activity with the item count', function () {
    auditTestAsset($this->city);
    auditTestAsset($this->city);

    $audit = app(StartAudit::class)->handle($this->city, null);

    $activity = Activity::query()->where('subject_type', 'inventory_audit')->sole();

    expect($activity->event)->toBe('inventory_audit.started')
        ->and($activity->subject_id)->toBe($audit->id)
        ->and($activity->properties['items'])->toBe(2)
        ->and($activity->shouldNotify())->toBeFalse();
});

test('only one open audit overlaps a city or center at a time', function (?string $first, ?string $second, bool $allowed) {
    $centers = ['center' => $this->center, 'other' => $this->otherCenter, null => null];
    auditTestStart($this->city, $centers[$first]);

    $start = fn () => app(StartAudit::class)->handle($this->city, $centers[$second]);

    if ($allowed) {
        expect($start()->center_id)->toBe($centers[$second]?->id);
    } else {
        expect($start)->toThrow(InvalidAssetState::class);
        expect(Audit::query()->count())->toBe(1);
    }
})->with([
    'city then city' => [null, null, false],
    'city then center' => [null, 'center', false],
    'center then city' => ['center', null, false],
    'center then the same center' => ['center', 'center', false],
    'center then another center' => ['center', 'other', true],
]);

test('another city and a closed audit do not block a new one', function () {
    $this->actingAs(auditTestUser($this->city, ['inventory.audit', 'inventory.view-all']));
    $first = auditTestStart($this->city);

    expect(app(StartAudit::class)->handle($this->away, null)->exists)->toBeTrue();

    Activity::withoutRecording(fn () => app(CloseAudit::class)->handle($first, true));

    expect(app(StartAudit::class)->handle($this->city, null)->isOpen())->toBeTrue();
});

test('a center of another city is refused', function () {
    $foreign = Center::factory()->create(['city_id' => $this->away->id]);

    expect(fn () => app(StartAudit::class)->handle($this->city, $foreign))->toThrow(InvalidAssetState::class)
        ->and(Audit::query()->count())->toBe(0);
});

test('a result is recorded with a trimmed note and the last write wins', function () {
    $asset = auditTestAsset($this->city);
    $audit = auditTestStart($this->city);

    $item = app(RecordAuditItem::class)->handle($audit, $asset->id, AuditResult::Damaged, '  Cracked screen  ');

    expect($item->result)->toBe(AuditResult::Damaged)
        ->and($item->note)->toBe('Cracked screen')
        ->and($item->checked_by)->toBe($this->auditor->id)
        ->and($item->checked_at)->not->toBeNull();

    $second = auditTestUser($this->city, ['inventory.audit']);
    $this->actingAs($second);
    $again = app(RecordAuditItem::class)->handle($audit, $asset->id, AuditResult::Found, '   ');

    expect($again->id)->toBe($item->id)
        ->and($audit->items()->sole()->result)->toBe(AuditResult::Found)
        ->and($audit->items()->sole()->note)->toBeNull()
        ->and($audit->items()->sole()->checked_by)->toBe($second->id)
        ->and($asset->fresh()->status)->toBe(AssetStatus::InStock);
});

test('an asset that is not on the audit is refused and nothing is written', function () {
    $listed = auditTestAsset($this->city);
    $forged = auditTestAsset($this->away);
    $audit = auditTestStart($this->city);

    foreach ([$forged->id, 99999999] as $assetId) {
        expect(fn () => app(RecordAuditItem::class)->handle($audit, $assetId, AuditResult::Found))->toThrow(InvalidAssetState::class);
    }

    expect($audit->items()->count())->toBe(1)
        ->and($audit->items()->sole()->asset_id)->toBe($listed->id)
        ->and($audit->items()->sole()->result)->toBeNull();
});

test('an asset in transit away is left off the list and cannot be added, while one on a draft is still counted', function () {
    [$moving, $onDraft, $home] = [auditTestAsset($this->city), auditTestAsset($this->city), auditTestAsset($this->city)];
    Activity::withoutRecording(function () use ($moving, $onDraft): void {
        Transfer::factory()->inTransit()->holding([$moving])->create(['from_city_id' => $this->city->id, 'to_city_id' => $this->away->id]);
        Transfer::factory()->draft()->holding([$onDraft])->create(['from_city_id' => $this->city->id, 'to_city_id' => $this->away->id]);
    });

    $audit = app(StartAudit::class)->handle($this->city, null);

    expect(auditTestAssetIds($audit))->toBe(collect([$onDraft->id, $home->id])->sort()->values()->all())
        ->and(fn () => app(AddAuditItem::class)->handle($audit, $moving->id))->toThrow(InvalidAssetState::class)
        ->and($audit->items()->count())->toBe(2);
});

test('an asset found off the list is added as found, not moved, and counted as a discrepancy', function () {
    $listed = auditTestAsset($this->city, ['center_id' => $this->center->id]);
    $elsewhere = auditTestAsset($this->city, ['center_id' => $this->otherCenter->id]);
    $audit = auditTestStart($this->city, $this->center);

    $item = app(AddAuditItem::class)->handle($audit, $elsewhere->id, ' Was in the office ');
    app(RecordAuditItem::class)->handle($audit, $listed->id, AuditResult::Found);

    expect($item->is_added)->toBeTrue()
        ->and($item->result)->toBe(AuditResult::Found)
        ->and($item->note)->toBe('Was in the office')
        ->and($elsewhere->fresh()->center_id)->toBe($this->otherCenter->id)
        ->and($elsewhere->fresh()->city_id)->toBe($this->city->id)
        ->and(AuditSummary::of($audit))->toBe(['total' => 2, 'found' => 2, 'missing' => 0, 'damaged' => 0, 'unrecorded' => 0, 'discrepancies' => 1]);

    app(CloseAudit::class)->handle($audit);

    expect($elsewhere->fresh()->center_id)->toBe($this->otherCenter->id)
        ->and($elsewhere->fresh()->last_verified_at)->not->toBeNull();
});

test('an asset cannot be added twice, when sold, or when the user cannot see it', function () {
    $listed = auditTestAsset($this->city);
    $sold = auditTestAsset($this->city, ['status' => AssetStatus::Sold]);
    $foreign = auditTestAsset($this->away);
    $audit = auditTestStart($this->city);

    foreach ([$listed->id, $sold->id, $foreign->id, 99999999] as $assetId) {
        expect(fn () => app(AddAuditItem::class)->handle($audit, $assetId))->toThrow(InvalidAssetState::class);
    }

    expect($audit->items()->count())->toBe(1);
});

test('a discrepancy is also a found asset that is registered in another city now', function () {
    $moved = auditTestAsset($this->city);
    $audit = auditTestStart($this->city);
    app(RecordAuditItem::class)->handle($audit, $moved->id, AuditResult::Found);

    expect(AuditSummary::of($audit)['discrepancies'])->toBe(0);

    Asset::query()->whereKey($moved->id)->update(['city_id' => $this->away->id]);

    expect(AuditSummary::of($audit)['discrepancies'])->toBe(1);
});

test('closing is refused while items have no result, and nothing changes', function () {
    $recorded = auditTestAsset($this->city);
    auditTestAsset($this->city);
    $audit = auditTestStart($this->city);
    app(RecordAuditItem::class)->handle($audit, $recorded->id, AuditResult::Found);

    expect(fn () => app(CloseAudit::class)->handle($audit))->toThrow(InvalidAssetState::class, '1')
        ->and($audit->fresh()->isOpen())->toBeTrue()
        ->and($recorded->fresh()->last_verified_at)->toBeNull();
});

test('closing with the confirmation marks the rest missing in one go', function () {
    $found = auditTestAsset($this->city);
    $rest = auditTestAsset($this->city);
    $audit = auditTestStart($this->city);
    app(RecordAuditItem::class)->handle($audit, $found->id, AuditResult::Found);

    $closed = app(CloseAudit::class)->handle($audit, true);

    $item = $audit->items()->where('asset_id', $rest->id)->sole();

    expect($closed->isOpen())->toBeFalse()
        ->and($closed->closed_by)->toBe($this->auditor->id)
        ->and($closed->closeOutcome)->toBe(['marked_missing' => 1, 'applied' => 1, 'verified' => 1, 'skipped' => 0])
        ->and($item->result)->toBe(AuditResult::Missing)
        ->and($item->note)->toBe(__('inventory.audits.not_found_at_close'))
        ->and($rest->fresh()->status)->toBe(AssetStatus::Missing);
});

test('closing applies the results to the assets, with one activity per written asset', function () {
    $found = auditTestAsset($this->city);
    $missing = auditTestAsset($this->city);
    $damaged = auditTestAsset($this->city, ['status' => AssetStatus::InUse]);
    $audit = auditTestStart($this->city);

    app(RecordAuditItem::class)->handle($audit, $found->id, AuditResult::Found);
    app(RecordAuditItem::class)->handle($audit, $missing->id, AuditResult::Missing, 'Not in the cabinet');
    app(RecordAuditItem::class)->handle($audit, $damaged->id, AuditResult::Damaged);
    Activity::query()->delete();

    $closed = app(CloseAudit::class)->handle($audit);

    expect($found->fresh()->last_verified_at)->not->toBeNull()
        ->and($found->fresh()->last_verified_by)->toBe($this->auditor->id)
        ->and($found->fresh()->status)->toBe(AssetStatus::InStock)
        ->and($missing->fresh()->status)->toBe(AssetStatus::Missing)
        ->and($missing->fresh()->last_verified_at)->toBeNull()
        ->and($damaged->fresh()->status)->toBe(AssetStatus::Broken)
        ->and($closed->closeOutcome)->toBe(['marked_missing' => 0, 'applied' => 2, 'verified' => 1, 'skipped' => 0]);

    $assetActivities = Activity::query()->where('subject_type', 'inventory_asset')->orderBy('id')->get();

    expect($assetActivities)->toHaveCount(2)
        ->and($assetActivities->pluck('event')->sort()->values()->all())->toBe(['inventory_asset.audit_damaged', 'inventory_asset.audit_missing'])
        ->and($assetActivities->firstWhere('subject_id', $missing->id)->properties['note'])->toBe('Not in the cabinet')
        ->and($assetActivities->firstWhere('subject_id', $missing->id)->properties['audit_id'])->toBe($audit->id)
        ->and($assetActivities->every(fn (Activity $activity): bool => ! $activity->shouldNotify()))->toBeTrue();

    $auditActivity = Activity::query()->where('subject_type', 'inventory_audit')->sole();

    expect($auditActivity->event)->toBe('inventory_audit.closed')
        ->and($auditActivity->properties['found'])->toBe(1)
        ->and($auditActivity->properties['missing'])->toBe(1)
        ->and($auditActivity->properties['damaged'])->toBe(1);
});

test('an asset that no longer allows the change is skipped and counted', function () {
    $disposed = auditTestAsset($this->city);
    $disposedFound = auditTestAsset($this->city);
    $alreadyMissing = auditTestAsset($this->city, ['status' => AssetStatus::Missing]);
    $brokenDamaged = auditTestAsset($this->city, ['status' => AssetStatus::Broken]);
    $audit = auditTestStart($this->city);

    app(RecordAuditItem::class)->handle($audit, $disposed->id, AuditResult::Missing);
    app(RecordAuditItem::class)->handle($audit, $disposedFound->id, AuditResult::Found);
    app(RecordAuditItem::class)->handle($audit, $alreadyMissing->id, AuditResult::Missing);
    app(RecordAuditItem::class)->handle($audit, $brokenDamaged->id, AuditResult::Damaged);
    Asset::query()->whereIn('id', [$disposed->id, $disposedFound->id])->update(['status' => AssetStatus::Disposed->value]);
    Activity::query()->delete();

    $closed = app(CloseAudit::class)->handle($audit);

    expect($closed->closeOutcome)->toBe(['marked_missing' => 0, 'applied' => 0, 'verified' => 0, 'skipped' => 2])
        ->and($disposed->fresh()->status)->toBe(AssetStatus::Disposed)
        ->and($disposedFound->fresh()->last_verified_at)->toBeNull()
        ->and($alreadyMissing->fresh()->status)->toBe(AssetStatus::Missing)
        ->and($brokenDamaged->fresh()->status)->toBe(AssetStatus::Broken)
        ->and(Activity::query()->where('subject_type', 'inventory_asset')->count())->toBe(0)
        ->and($closed->isOpen())->toBeFalse();
});

test('a closed audit is immutable', function () {
    $asset = auditTestAsset($this->city);
    $other = auditTestAsset($this->city);
    $audit = auditTestStart($this->city);
    app(RecordAuditItem::class)->handle($audit, $asset->id, AuditResult::Found);
    app(RecordAuditItem::class)->handle($audit, $other->id, AuditResult::Found);
    app(CloseAudit::class)->handle($audit);

    expect(fn () => app(RecordAuditItem::class)->handle($audit, $asset->id, AuditResult::Missing))->toThrow(InvalidAssetState::class)
        ->and(fn () => app(AddAuditItem::class)->handle($audit, auditTestAsset($this->city)->id))->toThrow(InvalidAssetState::class)
        ->and(fn () => app(CloseAudit::class)->handle($audit, true))->toThrow(InvalidAssetState::class)
        ->and($audit->items()->where('result', AuditResult::Found->value)->count())->toBe(2)
        ->and($audit->items()->count())->toBe(2);
});

test('the actions need inventory.audit in the audit\'s city', function () {
    $asset = auditTestAsset($this->city);
    $audit = auditTestStart($this->city);
    $this->actingAs(auditTestUser($this->away, ['inventory.audit']));
    $awayAudit = auditTestStart($this->away);
    $this->actingAs($this->auditor);
    $plain = auditTestUser($this->city, ['inventory.view-city', 'inventory.assign']);
    $awayAuditor = auditTestUser($this->away, ['inventory.audit']);

    $this->actingAs($plain);
    expect(fn () => app(StartAudit::class)->handle($this->away, null))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RecordAuditItem::class)->handle($audit, $asset->id, AuditResult::Found))->toThrow(AuthorizationException::class)
        ->and(fn () => app(AddAuditItem::class)->handle($audit, $asset->id))->toThrow(AuthorizationException::class)
        ->and(fn () => app(CloseAudit::class)->handle($audit, true))->toThrow(AuthorizationException::class);

    $this->actingAs($awayAuditor);
    expect(fn () => app(StartAudit::class)->handle($this->city, null))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RecordAuditItem::class)->handle($audit, $asset->id, AuditResult::Found))->toThrow(AuthorizationException::class)
        ->and(fn () => app(CloseAudit::class)->handle($audit, true))->toThrow(AuthorizationException::class)
        ->and(Audit::query()->visibleTo($awayAuditor)->pluck('id')->all())->toBe([$awayAudit->id])
        ->and(Audit::query()->visibleTo($plain)->count())->toBe(0)
        ->and(Audit::query()->visibleTo(auditTestUser($this->city, ['inventory.audit', 'inventory.view-all']))->count())->toBe(2)
        ->and($audit->fresh()->isOpen())->toBeTrue()
        ->and($audit->items()->sole()->result)->toBeNull();
});

test('the summary counts every outcome in a bounded number of queries for 300 items', function () {
    $audit = Activity::withoutRecording(fn (): Audit => Audit::factory()->create(['city_id' => $this->city->id, 'started_by' => $this->auditor->id]));
    $category = Asset::factory()->forCity($this->city)->create()->category_id;
    $assets = Activity::withoutRecording(fn () => Asset::factory()->forCity($this->city)->count(300)->create(['category_id' => $category]));

    $results = [AuditResult::Found->value, AuditResult::Missing->value, AuditResult::Damaged->value, null];
    $rows = $assets->values()->map(fn (Asset $asset, int $index): array => [
        'audit_id' => $audit->id,
        'asset_id' => $asset->id,
        'result' => $results[$index % 4],
        'is_added' => $index < 10,
        'created_at' => now(),
        'updated_at' => now(),
    ])->all();
    AuditItem::query()->insert($rows);

    DB::enableQueryLog();
    $summary = AuditSummary::of($audit);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($summary)->toBe(['total' => 300, 'found' => 75, 'missing' => 75, 'damaged' => 75, 'unrecorded' => 75, 'discrepancies' => 10])
        ->and($queries)->toBeLessThanOrEqual(1);
});
