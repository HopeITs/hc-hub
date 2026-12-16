<?php

use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Notifications\SubjectLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Modules\Tracking\Http\Controllers\ActivityPlanExportController;
use Modules\Tracking\Http\Controllers\DonorReportExportController;
use Modules\Tracking\Http\Controllers\DonorReportFileDownloadController;
use Modules\Tracking\Http\Controllers\DonorReportPrintController;
use Modules\Tracking\Http\Controllers\LegacyCenterRedirectController;
use Modules\Tracking\Http\Controllers\MonthlyReportFileDownloadController;
use Modules\Tracking\Http\Controllers\PlanUpdateExportController;
use Modules\Tracking\Http\Controllers\PlanUpdateFileDownloadController;
use Modules\Tracking\Http\Controllers\ProposalFileDownloadController;
use Modules\Tracking\Http\Controllers\ProposalFilePreviewController;
use Modules\Tracking\Http\Controllers\ReportFileDownloadController;
use Modules\Tracking\Http\Controllers\ReportFilePreviewController;
use Modules\Tracking\Http\Controllers\TaskFileDownloadController;
use Modules\Tracking\Http\Controllers\TaskFilePreviewController;
use Modules\Tracking\Models\ProgramTemplate;
use Modules\Tracking\Models\ReportTemplate;
use Modules\Tracking\Models\RiskLibrary;

/*
| Tracking pages. Loaded by TrackingServiceProvider inside the `web` group;
| the URLs and route names are the ones routes/web.php used to declare.
*/
Route::middleware(['auth', EnsureTwoFactorIsEnabled::class])->group(function () {
    // Open to everyone: the page lists only the viewer's own reviewer rows.
    Route::livewire('my-reviews', 'tracking::reviews.index')->name('reviews.index');

    Route::livewire('calendar', 'tracking::calendar.index')
        ->can('calendar.view')
        ->name('calendar.index');

    Route::livewire('strategies', 'tracking::strategies.index')
        ->can('strategies.view')
        ->name('strategies.index');

    Route::livewire('strategies/{strategy}', 'tracking::strategies.show')
        ->can('strategies.view')
        ->name('strategies.show');

    Route::livewire('strategies/{strategy}/plans/{program}', 'tracking::strategic-plans.show')
        ->can('strategies.view')
        ->name('strategic-plans.show');

    Route::livewire('programs', 'tracking::programs.index')
        ->can('programs.view')
        ->name('programs.index');

    Route::livewire('programs/{program}', 'tracking::programs.show')
        ->can('programs.view')
        ->name('programs.show');

    // Annual plans are the week-by-week activity plans agreed with MEAL
    // (2026-11-12); the older program × year targets plans stay reachable
    // under annual-plans/targets for the links targets and reports keep.
    Route::livewire('annual-plans', 'tracking::annual-plans.plans')
        ->can('annual-plans.view')
        ->name('annual-plans.index');

    Route::livewire('annual-plans/targets', 'tracking::annual-plans.index')
        ->can('annual-plans.view')
        ->name('annual-plans.targets');

    Route::livewire('annual-plans/targets/{annualPlan}', 'tracking::annual-plans.show')
        ->can('annual-plans.view')
        ->name('annual-plans.show');

    Route::livewire('annual-plans/{activityPlan}', 'tracking::annual-plans.plan')
        ->can('annual-plans.view')
        ->name('activity-plans.show');

    Route::get('annual-plans/{activityPlan}/export', ActivityPlanExportController::class)
        ->can('annual-plans.view')
        ->name('activity-plans.export');

    Route::livewire('annual-plans/{activityPlan}/updates/{location}/{month}', 'tracking::annual-plans.update')
        ->can('annual-plans.view')
        ->where('month', '\d{4}-\d{2}')
        ->name('plan-updates.show');

    Route::get('annual-plans/{activityPlan}/updates/{location}/{month}/export', PlanUpdateExportController::class)
        ->can('annual-plans.view')
        ->where('month', '\d{4}-\d{2}')
        ->name('plan-updates.export');

    Route::get('annual-plans/update-files/{planUpdateFile}', PlanUpdateFileDownloadController::class)
        ->can('annual-plans.view')
        ->name('plan-updates.files.download');

    // Project removal (spec 2026-12-09 §6.4): a center has no page of its own;
    // old links land on its card in the proposal, or on the proposal's file.
    // The old Projects register is the Centers page now.
    Route::redirect('projects', '/centers', 301)->name('legacy.centers');

    Route::get('projects/{slug}', [LegacyCenterRedirectController::class, 'show'])
        ->name('legacy.center');

    Route::get('projects/{slug}/files/{media}/download', [LegacyCenterRedirectController::class, 'file'])
        ->whereNumber('media')
        ->name('legacy.center.file');

    Route::livewire('risks', 'tracking::risks.index')
        ->can('risks.view')
        ->name('risks.index');

    Route::livewire('results', 'tracking::results.index')
        ->can('results.view')
        ->name('results.index');

    Route::livewire('indicator-library', 'tracking::indicator-library.index')
        ->can('indicator-library.view')
        ->name('indicator-library.index');

    Route::get('indicators', function (Request $request, SubjectLinks $links): RedirectResponse {
        $indicatorId = $request->integer('inspect');
        $destination = $indicatorId > 0 ? $links->routeFor('indicator', $indicatorId) : null;

        $parameters = $request->boolean('create') || $request->query('quick') === 'create'
            ? ['newIndicator' => 1, 'location' => $request->integer('location') ?: null]
            : [];

        return redirect()->to($destination ?? route('results.index', $parameters), 301);
    })
        ->can('indicators.view')
        ->name('indicators.index');

    Route::get('targets', function (Request $request, SubjectLinks $links): RedirectResponse {
        $indicatorId = $request->integer('indicator');
        $destination = $indicatorId > 0 ? $links->routeFor('indicator', $indicatorId) : null;

        if ($request->boolean('create') || $request->query('quick') === 'create') {
            [$url, $fragment] = array_pad(explode('#', $destination ?? route('results.index'), 2), 2, null);
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query([
                'newTarget' => 1,
                'targetIndicator' => $indicatorId > 0 && $destination !== null ? $indicatorId : null,
            ]);
            $destination = $url.($fragment === null ? '' : '#'.$fragment);
        }

        return redirect()->to($destination ?? route('results.index'), 301);
    })
        ->can('targets.view')
        ->name('targets.index');

    Route::livewire('tasks', 'tracking::tasks.index')
        ->can('tasks.view')
        ->name('tasks.index');

    Route::livewire('tasks/{task}', 'tracking::tasks.show')
        ->can('tasks.view')
        ->name('tasks.show');

    Route::get('tasks/{task}/files/{taskAttachment}/download', TaskFileDownloadController::class)
        ->can('tasks.view')
        ->middleware('throttle:files')
        ->name('tasks.files.download');

    Route::get('tasks/{task}/files/{taskAttachment}/preview', TaskFilePreviewController::class)
        ->can('tasks.view')
        ->middleware('throttle:files')
        ->name('tasks.files.preview');

    Route::livewire('proposals', 'tracking::proposals.index')
        ->can('proposals.view')
        ->name('proposals.index');

    // Every physical center the user may see; a center opens as its card on its proposal.
    // HR's facts on the centers join it for centers.view holders (hub-nav D20).
    Route::livewire('centers', 'tracking::centers.index')
        ->can('open-centers')
        ->name('centers.index');

    Route::livewire('proposals/{proposal}', 'tracking::proposals.show')
        ->can('view', 'proposal')
        ->name('proposals.show');

    Route::get('proposals/{proposal}/files/{media}/download', ProposalFileDownloadController::class)
        ->can('view', 'proposal')
        ->middleware('throttle:files')
        ->name('proposals.files.download');

    Route::get('proposals/{proposal}/files/{media}/preview', ProposalFilePreviewController::class)
        ->can('view', 'proposal')
        ->middleware('throttle:files')
        ->name('proposals.files.preview');

    Route::livewire('donors', 'tracking::donors.index')
        ->can('donors.view')
        ->name('donors.index');

    Route::livewire('donors/{donor}', 'tracking::donors.show')
        ->can('donors.view')
        ->name('donors.show');

    Route::livewire('funding-agreements', 'tracking::funding-agreements.index')
        ->can('funding-agreements.view')
        ->name('funding-agreements.index');

    Route::livewire('funding-agreements/{donorProposal}', 'tracking::funding-agreements.show')
        ->can('funding-agreements.view')
        ->name('funding-agreements.show');

    // The Donor reports list is gone (user, 2026-12-07): donor reports live in
    // the Report Tracker's Donor view. The name stays so stored notification
    // links, desk cards and old bookmarks land there.
    Route::permanentRedirect('donor-reports', '/active-reports?kind=donor')
        ->name('donor-reports.index');

    Route::livewire('donor-reports/compose', 'tracking::donor-reports.compose')
        ->can('reports.aggregate')
        ->name('donor-reports.compose');

    Route::livewire('donor-reports/{donorReport}', 'tracking::donor-reports.show')
        ->whereNumber('donorReport')
        ->can('view', 'donorReport')
        ->name('donor-reports.show');

    Route::get('donor-reports/{donorReport}/print', DonorReportPrintController::class)
        ->whereNumber('donorReport')
        ->can('view', 'donorReport')
        ->middleware('throttle:files')
        ->name('donor-reports.print');

    Route::get('donor-reports/{donorReport}/export', DonorReportExportController::class)
        ->whereNumber('donorReport')
        ->can('view', 'donorReport')
        ->middleware('throttle:files')
        ->name('donor-reports.export');

    Route::get('donor-reports/{donorReport}/files/{media}/download', DonorReportFileDownloadController::class)
        ->whereNumber(['donorReport', 'media'])
        ->middleware('throttle:files')
        ->name('donor-reports.files.download');

    // The My Reporting Duties page is gone (Managers UAT, 2026-11-10): Donor
    // "My reporting duties" is a view of the Report Tracker (2026-11-26). The
    // name stays so links stored in old notifications still open.
    Route::permanentRedirect('reporting-duties', '/active-reports?kind=duties')
        ->name('reporting-duties.index');

    Route::livewire('transfers', 'tracking::transfers.index')
        ->can('transfers.view')
        ->name('transfers.index');

    Route::livewire('active-reports', 'tracking::active-reports.index')
        ->can('reports.view')
        ->name('active-reports.index');

    Route::livewire('reports/monthly-matrix', 'tracking::reports.monthly-matrix')
        ->can('reports.combined')
        ->name('reports.monthly-matrix');

    Route::livewire('reports/{report}', 'tracking::reports.show')
        ->can('reports.view')
        ->name('reports.show');

    // The Monthly reports list is gone (user, 2026-12-07): monthly reports live
    // in the Report Tracker's Monthly view. The name stays so stored
    // notification links, desk panels and old bookmarks land there.
    Route::permanentRedirect('monthly-reports', '/active-reports?kind=monthly')
        ->name('monthly-reports.index');

    // The page authorizes MonthlyReportPolicy::view() in mount().
    Route::livewire('monthly-reports/{monthlyReport}', 'tracking::monthly-reports.show')
        ->can('reports.view')
        ->name('monthly-reports.show');

    // The file loads through $monthlyReport->files() (contracts §13.1 item 4).
    Route::get('monthly-reports/{monthlyReport}/files/{monthlyReportFile}/download', MonthlyReportFileDownloadController::class)
        ->whereNumber('monthlyReportFile')
        ->can('reports.view')
        ->middleware('throttle:files')
        ->name('monthly-reports.files.download');

    Route::get('reports/{report}/files/{reportFile}/download', ReportFileDownloadController::class)
        ->can('reports.view')
        ->middleware('throttle:files')
        ->name('reports.files.download');

    Route::get('reports/{report}/files/{reportFile}/preview', ReportFilePreviewController::class)
        ->can('reports.view')
        ->middleware('throttle:files')
        ->name('reports.files.preview');

    Route::livewire('admin/cities', 'tracking::admin.cities')
        ->can('open-cities')
        ->name('admin.cities.index');

    Route::livewire('admin/sectors', 'tracking::admin.sectors')
        ->can('sectors.view')
        ->name('admin.sectors.index');

    Route::livewire('admin/risk-library', 'tracking::admin.risk-library')
        ->can('viewAny', RiskLibrary::class)
        ->name('admin.risk-library.index');

    Route::livewire('admin/evidence-types', 'tracking::admin.evidence-types')
        ->can('evidence-types.manage')
        ->name('admin.evidence-types.index');

    Route::get('admin/narrative-questions', fn () => redirect()->route('report-templates.library.index', ['tab' => 'bank']))
        ->name('admin.narrative-questions.index');

    Route::livewire('report-templates/library', 'tracking::report-templates.library.index')
        ->can('viewAny', ProgramTemplate::class)
        ->name('report-templates.library.index');

    Route::livewire('report-templates/library/{programTemplate}', 'tracking::report-templates.library.show')
        ->can('view', 'programTemplate')
        ->name('report-templates.library.show');

    Route::livewire('report-templates', 'tracking::report-templates.index')
        ->can('report-templates.view')
        ->name('report-templates.index');

    Route::livewire('report-templates/create', 'tracking::report-templates.create')
        ->can('create', ReportTemplate::class)
        ->name('report-templates.create');

    Route::livewire('report-templates/{reportTemplate}', 'tracking::report-templates.show')
        ->can('view', 'reportTemplate')
        ->name('report-templates.show');

    Route::livewire('admin/accounts', 'tracking::admin.accounts')
        ->can('accounts.view')
        ->name('admin.accounts.index');
});
