<?php

declare(strict_types=1);

namespace Modules\Tracking;

use App\Models\Activity;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Tracking\Console\Commands\BackfillMonthlyReports;
use Modules\Tracking\Console\Commands\EnsureAnnualPlans2026;
use Modules\Tracking\Console\Commands\ImportProgramFramework;
use Modules\Tracking\Console\Commands\ImportStrategyPillars;
use Modules\Tracking\Console\Commands\PrefillActiveReportTemplates;
use Modules\Tracking\Console\Commands\PrepareMonthlyReports;
use Modules\Tracking\Console\Commands\RemindAnnualPlanUpdates;
use Modules\Tracking\Console\Commands\RemindProposalOwners;
use Modules\Tracking\Console\Commands\ScanPlanMilestones;
use Modules\Tracking\Console\Commands\SeedIndicatorLibrary;
use Modules\Tracking\Console\Commands\SendMonthlyDigest;
use Modules\Tracking\Console\TrackingSchedule;
use Modules\Tracking\Enums\DonorAttribution;
use Modules\Tracking\Events\LocationPeriodChanged;
use Modules\Tracking\Events\ProposalStatusChanged;
use Modules\Tracking\Events\ReportTemplateConfirmed;
use Modules\Tracking\Listeners\CreateStageTasksOnStatusChanged;
use Modules\Tracking\Listeners\GenerateMonthlyReportsForLocation;
use Modules\Tracking\Listeners\PrefillReportTemplates;
use Modules\Tracking\Listeners\RebaseProposalPlanOnApproval;
use Modules\Tracking\Listeners\ShiftActivitySchedulesOnApproval;
use Modules\Tracking\Models\AnnualPlan;
use Modules\Tracking\Models\Donor;
use Modules\Tracking\Models\DonorProposal;
use Modules\Tracking\Models\DonorReport;
use Modules\Tracking\Models\IndicatorProgress;
use Modules\Tracking\Models\MealCoverageAssignment;
use Modules\Tracking\Models\MonthlyReport;
use Modules\Tracking\Models\ProjectMember;
use Modules\Tracking\Models\Proposal;
use Modules\Tracking\Models\ProposalLocation;
use Modules\Tracking\Models\Report;
use Modules\Tracking\Models\ReportTemplate;
use Modules\Tracking\Models\ReportTemplateFiller;
use Modules\Tracking\Models\Result;
use Modules\Tracking\Models\StrategicPillar;
use Modules\Tracking\Models\Strategy;
use Modules\Tracking\Models\Supervision;
use Modules\Tracking\Models\Task;
use Modules\Tracking\Models\TaskAssignee;
use Modules\Tracking\Observers\ProgramObserver;
use Modules\Tracking\Policies\ProgramPolicy;
use Modules\Tracking\Support\ApprovalFollowUp;
use Modules\Tracking\Support\EmployeeOpenWork;
use Modules\Tracking\Support\EmployeeProjectsTab;
use Modules\Tracking\Support\Metrics\TrackingMetrics;
use Modules\Tracking\Support\MonthlyReportPreparers;
use Modules\Tracking\Support\ProjectMembersTimelineSource;
use Modules\Tracking\Support\Reporting\ActiveReports;
use Modules\Tracking\Support\Reports\TrackingReportCards;
use Modules\Tracking\Support\ReviewWorkItems;
use Modules\Tracking\Support\Settings\TrackingSettingCards;
use Modules\Tracking\Support\SupervisionMap;

/**
 * The tracking module: strategies, programs, projects, proposals, funding,
 * M&E and tasks. Its pages are Livewire components in the `tracking::`
 * namespace, its other views are under the `tracking::` view namespace, and
 * its routes keep the URLs and names they had before the module existed.
 *
 * Policies for Modules\Tracking\Models\* are found by Laravel's own guess
 * (Modules\Tracking\Policies\{Model}Policy). Program lives in Core, so its
 * policy is registered here by hand.
 */
class TrackingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One instance per request or job, so queue workers never hold stale values.
        $this->app->scoped(SupervisionMap::class);
        $this->app->scoped(ApprovalFollowUp::class);
        $this->app->scoped(MonthlyReportPreparers::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/resources/views', 'tracking');

        // Page SFCs: Route::livewire('...', 'tracking::proposals.index').
        Livewire::addNamespace('tracking', viewPath: __DIR__.'/resources/views/pages');

        // Component SFCs keep their short names (<livewire:proposals.logframe />).
        Livewire::addLocation(viewPath: __DIR__.'/resources/views/components');

        Gate::policy(Program::class, ProgramPolicy::class);

        $this->registerListeners();
        $this->registerEmployeeRelations();
        $this->registerCoreRelations();
        $this->forgetActiveReportsOnChange();

        $this->app->make(ModuleRegistry::class)->addEmployeeTabs(EmployeeProjectsTab::class);
        $this->app->make(ModuleRegistry::class)->addTimeline(ProjectMembersTimelineSource::class);
        $this->app->make(ModuleRegistry::class)->addMetrics(TrackingMetrics::class);
        $this->app->make(ModuleRegistry::class)->addSchedule(TrackingSchedule::class);
        $this->app->make(ModuleRegistry::class)->addWorkItems(ReviewWorkItems::class);
        $this->app->make(ModuleRegistry::class)->addReportCards(TrackingReportCards::class);
        $this->app->make(ModuleRegistry::class)->addHandoverSources(EmployeeOpenWork::class);
        $this->app->make(ModuleRegistry::class)->addSettingCards(TrackingSettingCards::class);

        $this->commands([
            BackfillMonthlyReports::class,
            EnsureAnnualPlans2026::class,
            ImportProgramFramework::class,
            ImportStrategyPillars::class,
            PrefillActiveReportTemplates::class,
            PrepareMonthlyReports::class,
            RemindAnnualPlanUpdates::class,
            RemindProposalOwners::class,
            ScanPlanMilestones::class,
            SeedIndicatorLibrary::class,
            SendMonthlyDigest::class,
        ]);

        if (! $this->app->routesAreCached()) {
            Route::middleware('web')->group(__DIR__.'/routes/web.php');
        }
    }

    /**
     * The listeners event discovery used to find in app/Listeners, registered
     * the same way discovery registers them (Class@method).
     */
    /**
     * The Report Tracker keeps each viewer's rows for a few minutes
     * (ActiveReports); a change to any record they are read from forgets them.
     */
    protected function forgetActiveReportsOnChange(): void
    {
        $models = [
            MonthlyReport::class,
            DonorReport::class,
            ReportTemplate::class,
            ProposalLocation::class,
            Proposal::class,
            DonorProposal::class,
            Donor::class,
            MealCoverageAssignment::class,
            ReportTemplateFiller::class,
            Supervision::class,
            Program::class,
        ];

        foreach ($models as $model) {
            $model::saved(fn () => ActiveReports::forget());
            $model::deleted(fn () => ActiveReports::forget());
        }

        Activity::created(function (Activity $activity): void {
            if (in_array($activity->event, ['user.role_changed', 'user.permissions_changed', 'role.permissions_changed', 'notification_settings.meal_manager_changed'], true)) {
                ActiveReports::forget();
            }
        });
    }

    protected function registerListeners(): void
    {
        Event::listen(ReportTemplateConfirmed::class, GenerateMonthlyReportsForLocation::class.'@handleReportTemplateConfirmed');
        Event::listen(LocationPeriodChanged::class, GenerateMonthlyReportsForLocation::class.'@handleLocationPeriodChanged');
        Event::listen(ProposalStatusChanged::class, PrefillReportTemplates::class.'@handle');
        Event::listen(ProposalStatusChanged::class, RebaseProposalPlanOnApproval::class.'@handle');
        Event::listen(ProposalStatusChanged::class, ShiftActivitySchedulesOnApproval::class.'@handle');
        Event::listen(ProposalStatusChanged::class, CreateStageTasksOnStatusChanged::class.'@handle');
    }

    /**
     * Tracking's relations on HR's Employee, kept here so HR does not depend
     * on Tracking. Names and keys are the ones Employee used to declare, so
     * eager loads, whereHas() and Blade keep working.
     */
    protected function registerEmployeeRelations(): void
    {
        Employee::resolveRelationUsing('managedAnnualPlans', fn (Employee $employee): HasMany => $employee->hasMany(AnnualPlan::class, 'manager_id'));
        Employee::resolveRelationUsing('locations', fn (Employee $employee): HasMany => $employee->hasMany(ProposalLocation::class, 'responsible_employee_id'));
        ProjectMember::resolveRelationUsing('employee', fn (ProjectMember $member): BelongsTo => $member->belongsTo(Employee::class, 'employee_id', 'id', 'employee'));
        ProposalLocation::resolveRelationUsing('responsible', fn (ProposalLocation $location): BelongsTo => $location->belongsTo(Employee::class, 'responsible_employee_id', 'id', 'responsible'));
        Employee::resolveRelationUsing('projectMemberships', fn (Employee $employee): HasMany => $employee->hasMany(ProjectMember::class));
        Employee::resolveRelationUsing('assignedTasks', fn (Employee $employee): HasManyThrough => $employee->hasManyThrough(Task::class, TaskAssignee::class, 'employee_id', 'id', 'id', 'task_id'));
    }

    /**
     * Tracking's side of the Core models, kept here so Core does not depend
     * on Tracking (D10): the relations Program and User used to declare (same
     * names and keys), the donor attribution cast and ProgramObserver.
     */
    protected function registerCoreRelations(): void
    {
        Program::castAttributeUsing('donor_attribution', DonorAttribution::class);
        Program::observe(ProgramObserver::class);

        Program::resolveRelationUsing('strategy', fn (Program $program): BelongsTo => $program->belongsTo(Strategy::class, 'strategy_id', 'id', 'strategy'));
        Program::resolveRelationUsing('pillar', fn (Program $program): BelongsTo => $program->belongsTo(StrategicPillar::class, 'strategic_pillar_id', 'id', 'pillar'));
        Program::resolveRelationUsing('locations', fn (Program $program): HasMany => $program->hasMany(ProposalLocation::class));
        Program::resolveRelationUsing('annualPlans', fn (Program $program): HasMany => $program->hasMany(AnnualPlan::class));
        Program::resolveRelationUsing('results', fn (Program $program): HasMany => $program->hasMany(Result::class)->programFramework());

        User::resolveRelationUsing('createdTasks', fn (User $user): HasMany => $user->hasMany(Task::class, 'created_by'));
        User::resolveRelationUsing('reports', fn (User $user): HasMany => $user->hasMany(Report::class));
        User::resolveRelationUsing('indicatorProgress', fn (User $user): HasMany => $user->hasMany(IndicatorProgress::class, 'recorded_by'));
    }
}
