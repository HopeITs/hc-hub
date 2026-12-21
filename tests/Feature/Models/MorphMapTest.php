<?php

use App\Models\Activity;
use App\Models\Role;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\AnnualLeaveRule;
use Modules\Hr\Models\AttendanceMonth;
use Modules\Hr\Models\Checklist;
use Modules\Hr\Models\ChecklistItem;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractAmendment;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\Course;
use Modules\Hr\Models\DefaultDeliverable;
use Modules\Hr\Models\Department as HrDepartment;
use Modules\Hr\Models\Education;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\EmployeeNote;
use Modules\Hr\Models\Experience;
use Modules\Hr\Models\Folder;
use Modules\Hr\Models\JobLevel;
use Modules\Hr\Models\LeaveBalance;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Models\LeaveType;
use Modules\Hr\Models\News;
use Modules\Hr\Models\Position;
use Modules\Hr\Models\PublicRecruitmentLink;
use Modules\Hr\Models\RecruitmentApplication;
use Modules\Hr\Models\RecruitmentCampaignInvite;
use Modules\Hr\Models\RecruitmentInterview;
use Modules\Hr\Models\RecruitmentInterviewEvaluation;
use Modules\Hr\Models\RecruitmentJobOffer;
use Modules\Inventory\Models\Asset as InventoryAsset;
use Modules\Inventory\Models\Audit as InventoryAudit;
use Modules\Inventory\Models\Disposal as InventoryDisposal;
use Modules\Inventory\Models\License as InventoryLicense;
use Modules\Inventory\Models\SimLine as InventorySimLine;
use Modules\Inventory\Models\SimPlan as InventorySimPlan;
use Modules\Inventory\Models\Transfer as InventoryTransfer;
use Modules\Hr\Models\RecruitmentTag;
use Modules\MediaRequests\Models\MediaAssistantLesson;
use Modules\MediaRequests\Models\MediaAssistantLog;
use Modules\MediaRequests\Models\MediaPackFile;
use Modules\MediaRequests\Models\MediaProofread;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Models\MediaRequestComment;
use Modules\Tracking\Models\Account;
use Modules\Tracking\Models\AnnualPlan;
use Modules\Tracking\Models\Donor;
use Modules\Tracking\Models\DonorProposal;
use Modules\Tracking\Models\DonorReport;
use Modules\Tracking\Models\Indicator;
use Modules\Tracking\Models\LibraryIndicator;
use Modules\Tracking\Models\MealCoverageAssignment;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\PlanIndicator;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\ProposalStatusNote;
use Modules\Tracking\Models\Report;
use Modules\Tracking\Models\ReportFile;
use Modules\Tracking\Models\ReportTemplate;
use Modules\Tracking\Models\Result;
use Modules\Tracking\Models\Risk;
use Modules\Tracking\Models\RiskLibrary;
use Modules\Tracking\Models\StrategicPillar;
use Modules\Tracking\Models\Strategy;
use Modules\Tracking\Models\Supervision;
use Modules\Tracking\Models\Task;
use Modules\Tracking\Models\TransfersTracking;

test('the morph map registers exactly the target sources, task sources, media owners, the permission model side and the activity subjects', function () {
    expect(Relation::morphMap())->toBe([
        'inventory_asset' => InventoryAsset::class,
        'inventory_sim_plan' => InventorySimPlan::class,
        'inventory_sim_line' => InventorySimLine::class,
        'inventory_license' => InventoryLicense::class,
        'inventory_transfer' => InventoryTransfer::class,
        'inventory_audit' => InventoryAudit::class,
        'inventory_disposal' => InventoryDisposal::class,
        'legacy_hr_activity' => Activity::class,
        'annual_leave_rule' => AnnualLeaveRule::class,
        'checklist' => Checklist::class,
        'checklist_item' => ChecklistItem::class,
        'contract_type' => ContractType::class,
        'default_deliverable' => DefaultDeliverable::class,
        'employee_note' => EmployeeNote::class,
        'job_level' => JobLevel::class,
        'leave_balance' => LeaveBalance::class,
        'leave_type' => LeaveType::class,
        'public_recruitment_link' => PublicRecruitmentLink::class,
        'recruitment_application' => RecruitmentApplication::class,
        'recruitment_campaign_invite' => RecruitmentCampaignInvite::class,
        'recruitment_interview_evaluation' => RecruitmentInterviewEvaluation::class,
        'recruitment_tag' => RecruitmentTag::class,
        // HR file owners for the encrypted copies.
        'contract_amendment' => ContractAmendment::class,
        'attendance_month' => AttendanceMonth::class,
        'recruitment_interview' => RecruitmentInterview::class,
        'recruitment_job_offer' => RecruitmentJobOffer::class,
        'annual_plan' => AnnualPlan::class,
        'proposal' => Proposal::class,
        'proposal_status_note' => ProposalStatusNote::class,
        'program' => Program::class,
        'department' => HrDepartment::class,
        'user' => User::class,
        'task' => Task::class,
        'strategy' => Strategy::class,
        'risk' => Risk::class,
        'risk_library' => RiskLibrary::class,
        'indicator' => Indicator::class,
        'plan_indicator' => PlanIndicator::class,
        'result' => Result::class,
        'report' => Report::class,
        'donor' => Donor::class,
        'donor_proposal' => DonorProposal::class,
        'donor_report' => DonorReport::class,
        'transfer' => TransfersTracking::class,
        'account' => Account::class,
        'role' => Role::class,
        'library_indicator' => LibraryIndicator::class,
        'strategic_pillar' => StrategicPillar::class,
        'meal_coverage' => MealCoverageAssignment::class,
        'supervision' => Supervision::class,
        'monthly_report' => MonthlyReport::class,
        'report_template' => ReportTemplate::class,
        'proposal_location' => ProposalLocation::class,
        'city' => City::class,
        'center' => Center::class,
        'employee' => Employee::class,
        'leave_request' => LeaveRequest::class,
        'contract' => Contract::class,
        'position' => Position::class,
        'education' => Education::class,
        'experience' => Experience::class,
        'course' => Course::class,
        'folder' => Folder::class,
        'news' => News::class,
        'media_request' => MediaRequest::class,
        'media_request_comment' => MediaRequestComment::class,
        'media_assistant_log' => MediaAssistantLog::class,
        'media_assistant_lesson' => MediaAssistantLesson::class,
        'media_proofread' => MediaProofread::class,
        'media_pack_file' => MediaPackFile::class,
    ]);
});

test('the morph map is enforced so an unmapped model has no morph class', function () {
    expect(Relation::requiresMorphMap())->toBeTrue()
        ->and((new AnnualPlan)->getMorphClass())->toBe('annual_plan')
        ->and((new Proposal)->getMorphClass())->toBe('proposal')
        ->and((new Program)->getMorphClass())->toBe('program')
        ->and((new HrDepartment)->getMorphClass())->toBe('department')
        ->and((new User)->getMorphClass())->toBe('user')
        ->and((new Task)->getMorphClass())->toBe('task')
        ->and((new Strategy)->getMorphClass())->toBe('strategy')
        ->and((new TransfersTracking)->getMorphClass())->toBe('transfer');

    (new ReportFile)->getMorphClass();
})->throws(ClassMorphViolationException::class);

test('a location row owns its files and its owner assignment under the proposal_location key', function () {
    $row = ProposalLocation::factory()->create();

    expect($row->getMorphClass())->toBe('proposal_location')
        ->and($row->media()->getMorphType())->toBe('mediable_type')
        ->and($row->media()->getMorphClass())->toBe('proposal_location')
        ->and($row->assignments()->getMorphClass())->toBe('proposal_location')
        ->and($row->ownerAssignment()->getMorphClass())->toBe('proposal_location');
});

test('each mapped key fits the fifty character source_type column', function () {
    foreach (array_keys(Relation::morphMap()) as $key) {
        expect(strlen($key))->toBeLessThanOrEqual(50);
    }
});
