<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Actions\Recruitment\RecruitmentApprovalService;
use Modules\Hr\Actions\Recruitment\RecruitmentNotifiedParties;
use Modules\Hr\Actions\Recruitment\RecruitmentRequestDraftService;
use Modules\Hr\Actions\Recruitment\RecruitmentRequestSubmissionService;
use Modules\Hr\Enums\Currency;
use Modules\Hr\Enums\RecruitmentEventType;
use Modules\Hr\Enums\RecruitmentRequestMode;
use Modules\Hr\Enums\RecruitmentRequestStatus;
use Modules\Hr\Enums\RecruitmentRequestType;
use Modules\Hr\Enums\RecruitmentScopeType;
use Modules\Hr\Enums\SalaryPer;
use Modules\Hr\Enums\WorkflowStepKey;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\JobLevel;
use Modules\Hr\Models\Position;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\RecruitmentRequestNotifiedParty;
use Modules\Hr\Models\RecruitmentWorkflowDefinition;
use Modules\Hr\Models\RecruitmentWorkflowDefinitionVersion;
use Modules\Hr\Models\RecruitmentWorkflowInstanceStep;
use Modules\Hr\Models\RecruitmentWorkflowStep;
use Modules\Hr\Support\Recruitment\Access;
use Modules\Hr\Support\Recruitment\Notifications\RecruitmentAccountantMissing;
use Modules\Hr\Support\Recruitment\Notifications\RecruitmentApprovalAwaiting;
use Modules\Hr\Support\Recruitment\Notifications\RecruitmentNoteAdded;
use Modules\Hr\Support\Recruitment\Notifications\RecruitmentRequestForInformation;
use Modules\Hr\Support\Recruitment\RecruitmentBootstrap;
use Modules\Hr\Support\Recruitment\RecruitmentConfig;

/*
| M3 (hc-hr c9ec2fe7): the financial approval step is retired, so a request
| runs Manager -> Governorate HR. The city's accountants and HR Syria are told
| of every submitted version instead; they read it and may add a note, but
| never decide it.
*/

beforeEach(function () {
    Notification::fake();

    if (config('recruitment') === null) {
        (new ReflectionProperty(RecruitmentConfig::class, 'loaded'))->setValue(null, false);
    }
    if (! app()->bound('hr.recruitment.leave-balances')) {
        (new ReflectionProperty(RecruitmentBootstrap::class, 'booted'))->setValue(null, false);
        RecruitmentBootstrap::boot();
    }

    foreach ([
        'recruitment-requests.view', 'recruitment-requests.manage', 'recruitment-requests.submit',
        'recruitment-requests.submit-without-manager', 'recruitment-requests.approve',
    ] as $name) {
        Permission::findOrCreate($name, 'web');
    }
    Role::findOrCreate('manager', 'web')->givePermissionTo('recruitment-requests.view', 'recruitment-requests.manage', 'recruitment-requests.submit');

    $this->contractType = ContractType::query()->find(3) ?? ContractType::factory()->create(['id' => 3]);
    $this->contractType->forceFill(['name_en' => 'Trial Volunteer Contract'])->save();

    $this->city = City::factory()->create(['slug' => 'lat']);
    $program = Program::factory()->unassigned()->create();
    $position = fn (array $attributes): Position => Position::factory()->create([
        'program_id' => $program->id,
        'city_id' => $this->city->id,
        'is_active' => true,
        ...$attributes,
    ]);
    $holder = function (Position $seat, ?string $role = null): User {
        $employee = Employee::factory()->create(['is_active' => true, 'city_id' => $this->city->id]);
        Contract::factory()->create(['employee_id' => $employee->id, 'position_id' => $seat->id, 'is_active' => true]);
        $factory = User::factory();

        return ($role === null ? $factory : $factory->role($role))->create(['employee_id' => $employee->id]);
    };

    // A top-level requester: his manager step is skipped, governorate HR decides.
    $managerSeat = $position(['job_level_id' => JobLevel::factory()->create(['grade' => 5])->id, 'max_emp' => 1, 'exist_emp' => 1]);
    $this->target = $position(['direct_manager_id' => $managerSeat->id, 'max_emp' => 1, 'exist_emp' => 0]);
    $this->requester = $holder($managerSeat, 'manager');
    $this->requester->givePermissionTo('recruitment-requests.submit-without-manager');

    // Latakia has its own HR, so HR Syria is only told, never asked.
    $this->governorateHr = User::factory()->role('HR-LAT')->create(['employee_id' => Employee::factory()->create(['is_active' => true])->id]);
    Role::findByName('HR-LAT', 'web')->givePermissionTo('recruitment-requests.view', 'recruitment-requests.approve');
    $this->hrSyria = User::factory()->role('HR-SYR')->create(['employee_id' => Employee::factory()->create(['is_active' => true])->id]);

    // The accountant: an active position in the city's finance department, nothing else.
    $finance = Department::factory()->create(['code' => 'Fin']);
    $this->accountant = $holder($position(['department_id' => $finance->id]));

    $this->workflow = function (array $stepKeys): RecruitmentWorkflowDefinitionVersion {
        RecruitmentWorkflowDefinitionVersion::query()->update(['is_active' => false]);
        $definition = RecruitmentWorkflowDefinition::query()->firstOrCreate(
            ['request_type' => RecruitmentRequestType::FillVacancy->value],
            ['name' => 'Fill vacancy', 'is_active' => true, 'created_by_user_id' => $this->governorateHr->id],
        );
        $version = $definition->versions()->forceCreate([
            'version_no' => (int) $definition->versions()->max('version_no') + 1,
            'rules_json' => ['normal_path' => ['manager', 'finance', 'governorate_hr']],
            'is_active' => true,
            'published_at' => now(),
        ]);
        $roles = [
            WorkflowStepKey::ManagerApproval->value => ['manager', RecruitmentScopeType::DirectReports->value],
            WorkflowStepKey::FinanceApproval->value => ['finance', RecruitmentScopeType::Organization->value],
            WorkflowStepKey::GovernorateHrApproval->value => ['HR', RecruitmentScopeType::City->value],
        ];
        foreach (array_values($stepKeys) as $index => $key) {
            RecruitmentWorkflowStep::query()->forceCreate([
                'definition_version_id' => $version->id,
                'step_order' => $index + 1,
                'step_key' => $key->value,
                'role_key' => $roles[$key->value][0],
                'scope_rule' => $roles[$key->value][1],
                'required_condition_json' => ['modes' => [RecruitmentRequestMode::Normal->value]],
            ]);
        }
        Access::flush();

        return $version;
    };

    $this->submitted = function (): RecruitmentRequest {
        $draft = app(RecruitmentRequestDraftService::class)->create($this->requester, [
            'request_type' => RecruitmentRequestType::FillVacancy->value,
            'position_id' => $this->target->id,
            'recruitment_reason' => 'operational_need',
            'priority' => 'normal',
            'volunteer_type' => 'onsite',
            'skills' => ['Excel'],
            'weekly_hours' => 20,
            'needed_by_date' => now()->addMonth()->toDateString(),
            'volunteer_period_start_date' => now()->addMonth()->toDateString(),
            'volunteer_period_end_date' => now()->addMonths(4)->toDateString(),
            'salary_amount' => 100,
            'currency' => Currency::USD->value,
            'salary_per' => SalaryPer::Month->value,
            'contract_type_id' => $this->contractType->id,
            'detailed_explanation' => 'The seat is empty.',
            'volunteers_required' => 1,
            'vacancy_id' => null,
        ]);

        return app(RecruitmentRequestSubmissionService::class)->submit($this->requester, $draft);
    };

    $this->steps = fn (RecruitmentRequest $request) => RecruitmentWorkflowInstanceStep::query()
        ->whereHas('workflowInstance', fn ($query) => $query->where('request_id', $request->id))
        ->with('workflowStep')
        ->get()
        ->sortBy(fn ($step) => $step->workflowStep->step_order)
        ->values();
});

test('a submitted request tells the city accountant and HR Syria once, and the accountant may only read and note it', function () {
    ($this->workflow)([WorkflowStepKey::ManagerApproval, WorkflowStepKey::GovernorateHrApproval]);

    $request = ($this->submitted)();
    // A retried click sends nothing twice.
    app(RecruitmentNotifiedParties::class)->inform($request, $this->requester);

    expect(RecruitmentRequestNotifiedParty::query()->where('request_id', $request->id)->pluck('party', 'user_id')->all())
        ->toEqual([
            $this->accountant->id => RecruitmentRequestNotifiedParty::ACCOUNTANT,
            $this->hrSyria->id => RecruitmentRequestNotifiedParty::HR_SYRIA,
        ])
        ->and($request->events()->where('event_type', RecruitmentEventType::NotifiedPartiesInformed->value)->count())->toBe(1);

    Notification::assertSentToTimes($this->accountant, RecruitmentRequestForInformation::class, 1);
    Notification::assertSentToTimes($this->hrSyria, RecruitmentRequestForInformation::class, 1);
    Notification::assertNotSentTo($this->governorateHr, RecruitmentRequestForInformation::class);
    Notification::assertNotSentTo($this->governorateHr, RecruitmentAccountantMissing::class);

    Access::flush();
    expect($this->accountant->can('view', $request))->toBeTrue()
        ->and($this->accountant->can('comment', $request))->toBeTrue()
        ->and($this->accountant->can('approve', $request))->toBeFalse()
        ->and($this->accountant->can('reject', $request))->toBeFalse()
        ->and(RecruitmentRequest::query()->visibleTo($this->accountant, true)->pluck('id')->all())->toBe([$request->id])
        ->and(RecruitmentRequest::query()->visibleTo($this->accountant)->pluck('id')->all())->toBe([]);

    $this->actingAs($this->accountant)->get(route('hr.recruitment.requests.show', $request->id))
        ->assertOk()
        ->assertSee(__('hr_recruitment.notes.notified_title'))
        ->assertSee(__('hr_recruitment.notes.add_note'));
});

test('nobody in the city holds a finance position: HR of the city is told instead', function () {
    ($this->workflow)([WorkflowStepKey::ManagerApproval, WorkflowStepKey::GovernorateHrApproval]);
    Contract::query()->where('employee_id', $this->accountant->employee_id)->update(['is_active' => false]);
    Role::findByName('HR-LAT', 'web')->givePermissionTo(Permission::findOrCreate('recruitment-requests.manage', 'web'));

    $request = ($this->submitted)();

    expect(RecruitmentRequestNotifiedParty::query()->where('request_id', $request->id)->pluck('party')->all())
        ->toBe([RecruitmentRequestNotifiedParty::HR_SYRIA]);
    Notification::assertSentTo($this->governorateHr, RecruitmentAccountantMissing::class);

    Access::flush();
    expect($this->accountant->can('view', $request))->toBeFalse();
});

test('a note keeps its author role, tells the requester and the current approver, and needs a say in the request', function () {
    ($this->workflow)([WorkflowStepKey::ManagerApproval, WorkflowStepKey::GovernorateHrApproval]);
    $request = ($this->submitted)();
    Access::flush();

    Livewire::actingAs($this->hrSyria)
        ->test('hr::recruitment.requests.show', ['requestId' => $request->id])
        ->set('noteBody', '  The budget line is not open yet.  ')
        ->call('addComment')
        ->assertHasNoErrors()
        ->assertSet('noteBody', '');

    $comment = $request->comments()->sole();
    expect($comment->body)->toBe('The budget line is not open yet.')
        ->and($comment->author_role)->toBe('HR-SYR')
        ->and($request->events()->where('event_type', RecruitmentEventType::CommentAdded->value)->count())->toBe(1);

    Notification::assertSentTo($this->requester, RecruitmentNoteAdded::class);
    Notification::assertSentTo($this->governorateHr, RecruitmentNoteAdded::class);
    Notification::assertNotSentTo($this->hrSyria, RecruitmentNoteAdded::class);

    // Reading a request is not a say in it.
    $bystander = User::factory()->role('manager')->create(['employee_id' => Employee::factory()->create(['is_active' => true])->id]);
    expect($bystander->can('comment', $request))->toBeFalse();
});

test('a new workflow skips no finance step, and the retiring migration moves a request waiting on finance to governorate HR', function () {
    // The old three-stop road, with a request already waiting on finance.
    $old = ($this->workflow)([WorkflowStepKey::ManagerApproval, WorkflowStepKey::FinanceApproval, WorkflowStepKey::GovernorateHrApproval]);
    $request = ($this->submitted)();
    [$manager, $finance, $governorate] = ($this->steps)($request)->all();
    expect($request->workflowInstances()->value('current_step_order'))->toBe(2)
        ->and($manager->decision_reason)->toStartWith('skip:');

    $migration = require base_path('modules/Hr/database/migrations/2026_12_09_000001_retire_recruitment_finance_step.php');
    $migration->up();
    // A second run changes nothing.
    $migration->up();

    $new = RecruitmentWorkflowDefinitionVersion::query()->where('is_active', true)->sole();
    expect($old->fresh()->is_active)->toBeFalse()
        ->and($old->steps()->count())->toBe(3)
        ->and($new->steps()->pluck('step_key', 'step_order')->all())->toBe([
            1 => WorkflowStepKey::ManagerApproval->value,
            2 => WorkflowStepKey::GovernorateHrApproval->value,
        ])
        ->and($new->rules_json['normal_path'])->toBe(['manager', 'governorate_hr'])
        ->and($finance->fresh()->decision_reason)->toBe('skip:4')
        ->and($request->workflowInstances()->value('current_step_order'))->toBe(3)
        ->and($governorate->fresh()->assigned_user_id)->toBe($this->governorateHr->id)
        ->and($request->events()->where('event_type', RecruitmentEventType::StepSkipped->value)->count())->toBe(2);
    Notification::assertSentToTimes($this->governorateHr, RecruitmentApprovalAwaiting::class, 1);

    // Governorate HR's approval ends it: the skipped finance step is never waited on.
    Access::flush();
    app(RecruitmentApprovalService::class)->approve($this->governorateHr, $governorate->fresh(), 1);
    expect($request->fresh()->status)->toBe(RecruitmentRequestStatus::Applied->value);

    // A request raised now runs on the new version and never meets finance.
    $this->target = Position::factory()->create($this->target->only(['program_id', 'city_id', 'is_active', 'direct_manager_id', 'max_emp', 'exist_emp']));
    $next = ($this->submitted)();
    expect(($this->steps)($next)->map(fn ($step) => $step->workflowStep->step_key)->all())
        ->toBe([WorkflowStepKey::ManagerApproval->value, WorkflowStepKey::GovernorateHrApproval->value]);
});
