<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Hr\Enums\BadgeType;
use Modules\Hr\Models\Badge;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\RecruitmentRequestEvent;
use Modules\Hr\Models\RecruitmentRequestPositionDetail;
use Modules\Hr\Models\RecruitmentRequestVersion;
use Modules\Hr\Support\PlainPayFigures;
use Modules\Hr\Support\SalaryCipher;

/*
| The last pay figures hc-hr keeps in the clear are ciphertext in the hub
| (owner decision 2026-12-11): a badge's money, and a recruitment request's
| salary in its details row, its draft, its versions and its edit history.
*/

test('a badge amount is stored as ciphertext and read back as the figure', function () {
    $badge = Badge::factory()->for(Employee::factory())->create(['type' => (string) BadgeType::Salary_Increase->value, 'amount' => '1500']);

    $raw = DB::table('badges')->where('id', $badge->id)->value('amount');

    expect($raw)->not->toContain('1500')
        ->and(app(SalaryCipher::class)->decrypt($raw))->toBe('1500.00')
        ->and($badge->fresh()->amount)->toBe('1500.00');
});

test('a request salary is ciphertext in its details row, its snapshot and the changes of an edit', function () {
    $detail = new RecruitmentRequestPositionDetail(['salary_amount' => 1200]);
    $version = new RecruitmentRequestVersion;
    $version->snapshot_json = ['salary_amount' => 1200, 'currency' => 2];
    $event = new RecruitmentRequestEvent;
    $event->meta = ['changes' => ['salary_amount' => ['category' => 2, 'from' => 1200, 'to' => 1300], 'priority' => ['category' => 3, 'from' => 'normal', 'to' => 'high']]];

    expect($detail->getAttributes()['salary_amount'])->not->toContain('1200')
        ->and($detail->salary_amount)->toBe('1200.00')
        ->and($version->getAttributes()['snapshot_json'])->not->toContain('1200')
        ->and($version->snapshot_json)->toBe(['salary_amount' => 1200, 'currency' => 2])
        ->and($event->getAttributes()['meta'])->not->toContain('1200')->not->toContain('1300')->toContain('"from":"normal"')
        ->and($event->meta['changes']['salary_amount'])->toBe(['category' => 2, 'from' => 1200, 'to' => 1300]);
});

test('plain figures on file are encrypted once, and a second run changes nothing', function () {
    $badge = Badge::factory()->for(Employee::factory())->create(['type' => (string) BadgeType::Salary_Increase->value]);
    DB::table('badges')->where('id', $badge->id)->update(['amount' => '250.00', 'current_salary' => '400.00']);

    Schema::disableForeignKeyConstraints();
    $eventId = DB::table('recruitment_request_events')->insertGetId([
        'recruitment_request_id' => 999999, 'event_type' => 1, 'actor_role' => 'HR',
        'meta' => json_encode(['changes' => ['salary_amount' => ['category' => 2, 'from' => 100, 'to' => 150]]]),
    ]);
    Schema::enableForeignKeyConstraints();

    app(PlainPayFigures::class)->encrypt();
    $once = [DB::table('badges')->where('id', $badge->id)->value('amount'), DB::table('recruitment_request_events')->where('id', $eventId)->value('meta')];
    app(PlainPayFigures::class)->encrypt();

    expect($once[0])->not->toBe('250.00')
        ->and($badge->fresh()->amount)->toBe('250.00')
        ->and($badge->fresh()->current_salary)->toBe('400.00')
        ->and($once[1])->not->toContain('100')->not->toContain('150')
        ->and(RecruitmentRequestEvent::query()->find($eventId)->meta['changes']['salary_amount'])->toBe(['category' => 2, 'from' => 100, 'to' => 150])
        ->and([DB::table('badges')->where('id', $badge->id)->value('amount'), DB::table('recruitment_request_events')->where('id', $eventId)->value('meta')])->toBe($once);
});
