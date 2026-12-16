<?php

use App\Models\Activity;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;

test('the HR activity merge preserves historical dates and typed changes and can be repeated', function () {
    $actor = User::factory()->create();
    $employee = Employee::factory()->create();
    $date = '2026-06-01 10:11:12';
    $sourceId = DB::table('hr_activity_log')->insertGetId([
        'log_name' => 'employees',
        'description' => 'Employee updated',
        'event' => 'updated',
        'causer_type' => 'App\Models\User',
        'causer_id' => $actor->id,
        'subject_type' => 'App\Models\Employee',
        'subject_id' => $employee->id,
        'properties' => json_encode(['old' => ['is_active' => false], 'attributes' => ['is_active' => true, 'grade' => 3]]),
        'created_at' => $date,
        'updated_at' => $date,
    ]);
    Bus::fake();
    Notification::fake();

    $this->artisan('hub:merge-hr-activity')->expectsOutputToContain('Copied: 1')->assertSuccessful();
    $this->artisan('hub:merge-hr-activity')->expectsOutputToContain('Copied: 0')->expectsOutputToContain('Skipped: 1')->assertSuccessful();

    $activity = Activity::query()->where('properties->hr_activity_log_id', $sourceId)->sole();
    expect($activity->getRawOriginal('created_at'))->toBe($date)
        ->and($activity->getRawOriginal('updated_at'))->toBe($date)
        ->and($activity->module)->toBe('hr')
        ->and($activity->event)->toBe('updated')
        ->and($activity->actor_id)->toBe($actor->id)
        ->and($activity->subject_type)->toBe($employee->getMorphClass())
        ->and($activity->subject_id)->toBe($employee->id)
        ->and($activity->employee_id)->toBe($employee->id)
        ->and($activity->changes)->toMatchArray(['is_active' => [false, true], 'grade' => [null, 3]])
        ->and($activity->shouldNotify())->toBeFalse();
    Bus::assertNothingDispatched();
    Notification::assertNothingSent();
});

test('dry run reports unmapped references without writing and a real run keeps the legacy details', function () {
    $sourceId = DB::table('hr_activity_log')->insertGetId([
        'description' => 'Legacy change',
        'causer_type' => 'App\Models\User',
        'causer_id' => 999999,
        'subject_type' => 'App\Models\RetiredRecord',
        'subject_id' => 12,
        'properties' => json_encode(['causer_name' => 'Former colleague', 'attributes' => ['password' => 'test-only secret']]),
        'created_at' => '2026-06-01 10:11:12',
    ]);

    $before = Activity::query()->count();
    $this->artisan('hub:merge-hr-activity', ['--dry-run' => true])
        ->expectsOutputToContain('Would copy: 1')
        ->expectsOutputToContain('Skipped: 0')
        ->expectsOutputToContain('Unmapped rows: 1')
        ->assertSuccessful();
    expect(Activity::query()->count())->toBe($before);

    $this->artisan('hub:merge-hr-activity')->assertSuccessful();
    $activity = Activity::query()->where('properties->hr_activity_log_id', $sourceId)->sole();
    expect($activity->actor_id)->toBeNull()
        ->and($activity->subject)->toBeNull()
        ->and($activity->properties)->toMatchArray([
            'legacy_causer_id' => 999999,
            'legacy_actor_name' => 'Former colleague',
            'legacy_subject_type' => 'App\Models\RetiredRecord',
            'legacy_subject_id' => 12,
        ])
        ->and($activity->changes)->not->toHaveKey('password');
});
