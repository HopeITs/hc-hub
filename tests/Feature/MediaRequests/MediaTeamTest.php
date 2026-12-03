<?php

use App\Support\EmployeeProfile;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\MediaRequests\Support\MediaTeam;

/*
| The media team resolver (M04): who works, manages and approves media
| requests, read from hub permissions, programs.manager_id and HR titles.
*/

function mediaTeam(): MediaTeam
{
    $team = app(MediaTeam::class);
    $team->flush();

    return $team;
}

/**
 * A Media Team account whose HR position carries the given title.
 */
function mediaMemberTitled(string $title): User
{
    $employeeId = insertHrEmployee();
    insertHrContract($employeeId, insertHrPosition(insertHrDepartment(), $title));
    EmployeeProfile::forgetRememberedLookup();

    return userWithRole('Media Team', $employeeId);
}

test('the media team is the active work holders, without administrators', function () {
    $member = userWithRole('Media Team');
    $inactive = userWithRole('Media Team', insertHrEmployee(isActive: false));
    $admin = userWithRole('Super Admin');
    $manager = userWithRole('Managers');

    expect(mediaTeam()->members()->modelKeys())->toBe([$member->id])
        ->and(mediaTeam()->isMember($member))->toBeTrue()
        ->and(mediaTeam()->isMember($admin))->toBeTrue()
        ->and(mediaTeam()->isMember($manager))->toBeFalse()
        ->and(mediaTeam()->isMember(null))->toBeFalse()
        ->and(mediaTeam()->members()->contains($inactive))->toBeFalse();
});

test('the media manager is the manage holder', function () {
    $mediaManager = userWithRole('Media Manager');
    $generalManager = userWithRole('General Manager');
    $member = userWithRole('Media Team');
    userWithRole('Super Admin');

    expect(mediaTeam()->managers()->modelKeys())->toEqualCanonicalizing([$mediaManager->id, $generalManager->id])
        ->and(mediaTeam()->canManage($mediaManager))->toBeTrue()
        ->and(mediaTeam()->isMember($mediaManager))->toBeTrue()
        ->and(mediaTeam()->canManage($generalManager))->toBeTrue()
        ->and(mediaTeam()->canManage($member))->toBeFalse();
});

test('a program is approved by its manager when they hold approve', function () {
    $approver = userWithRole('Managers');
    $program = Program::factory()->create(['manager_id' => $approver->employee_id]);
    $other = Program::factory()->create();

    expect(mediaTeam()->programApprover($program)?->id)->toBe($approver->id)
        ->and(mediaTeam()->approvedProgramIds($approver))->toBe([$program->id])
        ->and(mediaTeam()->approvesFor($approver, $program->id))->toBeTrue()
        ->and(mediaTeam()->approvesFor($approver, $other->id))->toBeFalse()
        ->and(mediaTeam()->approvesFor($approver, null))->toBeFalse();
});

test('a program has no approver without a manager, an account or the permission', function () {
    $withoutManager = Program::factory()->unassigned()->create();
    $managerWithoutAccount = Program::factory()->create();
    $member = userWithRole('Media Team');
    $managedByMember = Program::factory()->create(['manager_id' => $member->employee_id]);

    expect(mediaTeam()->programApprover($withoutManager))->toBeNull()
        ->and(mediaTeam()->programApprover($managerWithoutAccount))->toBeNull()
        ->and(mediaTeam()->programApprover($managedByMember))->toBeNull()
        ->and(mediaTeam()->programApprover(null))->toBeNull()
        ->and(mediaTeam()->approvedProgramIds($member))->toBe([]);
});

test('accounts and HR employees bridge both ways', function () {
    $user = userWithRole('Media Team');
    $loneEmployee = insertHrEmployee();

    expect(mediaTeam()->userOf($user->employee_id)?->id)->toBe($user->id)
        ->and(mediaTeam()->userOf($loneEmployee))->toBeNull()
        ->and(mediaTeam()->userOf(null))->toBeNull()
        ->and(array_keys(mediaTeam()->usersByEmployeeId([$user->employee_id, $loneEmployee])))->toBe([$user->employee_id])
        ->and(mediaTeam()->employeeOf($user)?->getKey())->toBe($user->employee_id);
});

test('a user without an employee has no employee, approvals or skills', function () {
    $user = User::factory()->create(['employee_id' => null]);

    expect(mediaTeam()->employeeOf($user))->toBeNull()
        ->and(mediaTeam()->employeeOf(null))->toBeNull()
        ->and(mediaTeam()->approvedProgramIds($user))->toBe([])
        ->and(mediaTeam()->skillsOf($user))->toBe([])
        ->and(mediaTeam()->skillRank($user, 'design'))->toBe(2);
});

test('a request type maps to its specialty', function (?string $service, ?string $type, ?string $specialty) {
    expect(mediaTeam()->specialty($service, $type))->toBe($specialty);
})->with([
    'design' => ['001', 'poster', 'design'],
    'pack' => ['000', null, 'design'],
    'photo' => ['002', 'event', 'photo'],
    'filming' => ['003', 'shoot', 'video'],
    'editing' => ['003', 'export', 'montage'],
    'unknown video type' => ['003', 'other', null],
    'no service' => [null, null, null],
]);

test('skills come from the HR title, on-need parts ranked second', function () {
    $videographer = mediaMemberTitled('Videographer / Editor / Photographer (on need)');
    $designer = mediaMemberTitled('Graphic Designer');

    expect(mediaTeam()->skillsOf($videographer))->toBe(['video', 'montage'])
        ->and(mediaTeam()->extraSkillsOf($videographer))->toBe(['photo'])
        ->and(mediaTeam()->skillRank($videographer, 'video'))->toBe(0)
        ->and(mediaTeam()->skillRank($videographer, 'photo'))->toBe(1)
        ->and(mediaTeam()->skillRank($videographer, 'design'))->toBe(2)
        ->and(mediaTeam()->membersFor('photo')->modelKeys())->toBe([$videographer->id, $designer->id])
        ->and(mediaTeam()->membersFor('design')->modelKeys())->toBe([$designer->id, $videographer->id]);
});
