<?php

use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Enums\News\NewsStatus;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\News;

/**
 * News review (hc-hr HR-040): a manager publishes to their own team; anything
 * wider waits for the HR of their governorate, who approve it or reject it
 * with a reason.
 */

/**
 * A manager in a governorate with one report, their HR, and an HR elsewhere.
 *
 * @return array{manager: User, report: int, outsider: int, hr: User, otherHr: User}
 */
function newsReviewSetup(): array
{
    $city = City::query()->findOrFail(insertHrCity());
    $otherCity = City::query()->findOrFail(insertHrCity('Homs', 'حمص'));
    $department = insertHrDepartment();

    $managerSeat = insertHrPosition($department, 'Manager', cityId: $city->id);
    $manager = insertHrEmployee($city->id);
    insertHrContract($manager, $managerSeat);

    $report = insertHrEmployee($city->id, 'Rami');
    insertHrContract($report, insertHrPosition($department, 'Officer', directManagerId: $managerSeat, cityId: $city->id));

    $outsider = insertHrEmployee($city->id, 'Nour');
    insertHrContract($outsider, insertHrPosition($department, 'Officer', cityId: $city->id));

    $managerUser = userWithRole('Managers', $manager);
    $managerUser->givePermissionTo(['news.view', 'news.create', 'news.update']);

    $hrEmployee = insertHrEmployee($city->id, 'Hala');
    insertHrContract($hrEmployee, insertHrPosition($department, 'HR officer', cityId: $city->id));
    $hr = userWithRole('HR-'.strtoupper($city->slug), $hrEmployee);
    $hr->givePermissionTo(['news.view', 'news.create', 'news.update']);

    $otherHrEmployee = insertHrEmployee($otherCity->id, 'Omar');
    insertHrContract($otherHrEmployee, insertHrPosition($department, 'HR officer', cityId: $otherCity->id));
    $otherHr = userWithRole('HR-'.strtoupper($otherCity->slug), $otherHrEmployee);

    // A running contract has an end date (Contract::scopeActiveNow).
    Contract::query()->update(['end_date' => now()->addYear()->toDateString()]);

    return ['manager' => $managerUser, 'report' => $report, 'outsider' => $outsider, 'hr' => $hr, 'otherHr' => $otherHr];
}

function writeNews(User $author, string $audienceType, array $audienceIds): News
{
    Livewire::actingAs($author)->test('hr::news.form')
        ->set('titleAr', 'اجتماع الفريق')
        ->set('descriptionAr', 'نص الخبر')
        ->set('audienceType', $audienceType)
        ->set('audienceIds', array_map('strval', $audienceIds))
        ->call('save', 'publish')
        ->assertHasNoErrors();

    return News::query()->latest('id')->firstOrFail();
}

test('a manager publishes to their own team straight away and HR is told for information', function () {
    $setup = newsReviewSetup();

    $news = writeNews($setup['manager'], 'employees', [$setup['report']]);

    expect($news->status)->toBe(NewsStatus::Published)
        ->and($setup['hr']->notifications()->count())->toBe(1);
});

test('a manager writing to more than their team waits for their governorate HR, who approves it', function () {
    $setup = newsReviewSetup();

    Livewire::actingAs($setup['manager'])->test('hr::news.form')
        ->assertSet('audienceType', 'employees')
        ->set('audienceType', 'all')
        ->assertSee(__('hr_news.form.needs_approval'));

    $news = writeNews($setup['manager'], 'employees', [$setup['report'], $setup['outsider']]);

    expect($news->status)->toBe(NewsStatus::Pending)
        ->and(News::query()->released()->whereKey($news->id)->exists())->toBeFalse()
        ->and($setup['hr']->notifications()->count())->toBe(1)
        ->and($setup['otherHr']->notifications()->count())->toBe(0);

    Livewire::actingAs($setup['otherHr'])->test('hr::news.show', ['news' => $news])
        ->assertDontSee(__('hr_news.review.title'))
        ->call('confirmApprove')
        ->assertForbidden();

    Livewire::actingAs($setup['hr'])->test('hr::news.show', ['news' => $news])
        ->assertSee(__('hr_news.review.title'))
        ->call('confirmApprove')
        ->assertSet('showApproveModal', true)
        ->call('approve');

    expect($news->fresh()->status)->toBe(NewsStatus::Published)
        ->and($news->fresh()->reviewed_by)->toBe($setup['hr']->id)
        ->and($setup['manager']->notifications()->count())->toBe(1);
});

test('rejecting needs a reason, which the author reads', function () {
    $setup = newsReviewSetup();
    $news = writeNews($setup['manager'], 'all', []);

    $page = Livewire::actingAs($setup['hr'])->test('hr::news.show', ['news' => $news])
        ->call('confirmReject')
        ->assertHasErrors(['reviewNote' => 'required'])
        ->set('reviewNote', 'Please narrow the audience.')
        ->call('confirmReject')
        ->call('reject');

    expect($news->fresh()->status)->toBe(NewsStatus::Rejected)
        ->and($news->fresh()->review_note)->toBe('Please narrow the audience.');

    Livewire::actingAs($setup['manager'])->test('hr::news.show', ['news' => $news])
        ->assertSee('Please narrow the audience.');

    $page->call('confirmApprove')->assertForbidden();
});

test('HR publishes to everyone without asking anyone', function () {
    $setup = newsReviewSetup();

    expect(writeNews($setup['hr'], 'all', [])->status)->toBe(NewsStatus::Published);
});
