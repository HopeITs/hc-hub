<?php

declare(strict_types=1);

namespace Modules\Hr\Console;

use App\Support\Modules\Contracts\ScheduleSource;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Hr\Console\Journeys\DeactivateDepartedEmployees;
use Modules\Hr\Console\Journeys\SendContractExpirationWarnings;
use Modules\Hr\Console\Journeys\SendNewColleagueWelcomes;
use Modules\Hr\Console\Journeys\SendOnboardingStepReminders;
use Modules\Hr\Console\Journeys\SendOrientationReminders;
use Modules\Hr\Console\Journeys\TrackRenewalJourneys;
use Modules\Hr\Support\Recruitment\Console\ApplyDueRecruitmentRequests;
use Modules\Hr\Support\Recruitment\Console\AutoShortlistRecruitmentCampaigns;
use Modules\Hr\Support\Recruitment\Console\ExpireRecruitmentJobOffers;
use Modules\Hr\Support\Recruitment\Console\RedispatchRecruitmentRejectionNotices;
use Modules\Hr\Support\Recruitment\Console\ScanRecruitmentFiles;
use Modules\Hr\Support\Recruitment\Console\SendRecruitmentInterviewReminders;
use Modules\Hr\Support\Recruitment\Console\SweepRecruitmentRetention;
use Modules\Hr\Support\Recruitment\Console\SyncRecruitmentCampaignStates;

/**
 * HR's background jobs, at the times the HR app ran them.
 */
final class HrSchedule implements ScheduleSource
{
    public function schedule(Schedule $schedule): void
    {
        // Evening contract runs, in this order: amendments take effect on their date, then ended
        // contracts go inactive and free their seat, then the ones that renew get a successor
        // (which so inherits the amended terms). The weekly check logs a broken amendment history.
        // Trials entering their last third get a review first, before tonight's contract sweeps.
        $schedule->command(StartProbationReviewsCommand::class)->dailyAt('21:20')->withoutOverlapping()->onOneServer();
        $schedule->command(ApplyContractAmendmentsCommand::class)->dailyAt('21:25')->withoutOverlapping()->onOneServer();
        $schedule->command(DeactivateExpiredContractsCommand::class)->dailyAt('21:30')->withoutOverlapping()->onOneServer();
        $schedule->command(ProcessContractAutoRenewalsCommand::class)->dailyAt('21:35')->withoutOverlapping()->onOneServer();
        $schedule->command(CheckContractAmendmentsCommand::class)->weeklyOn(0, '06:00')->onOneServer();
        // Weekly: a bulk import or raw query can leave a seat counter off or a position over max_emp; this logs it (exits 1).
        $schedule->command(RecountPositionSeatsCommand::class, ['--check' => true])->weeklyOn(0, '06:05')->withoutOverlapping()->onOneServer();
        // People who left over a month ago with no termination reason: HR of the city, once a month.
        $schedule->command(RemindMissingLeavingReasonsCommand::class)->monthlyOn(1, '08:30')->withoutOverlapping()->onOneServer();

        // Journeys (as the HR app ran them): expiry warnings and overdue orientations in the
        // morning; renewal journeys, then departed volunteers, after the evening contract runs.
        $schedule->command(SendContractExpirationWarnings::class)->dailyAt('08:00')->withoutOverlapping()->onOneServer();
        $schedule->command(SendOrientationReminders::class)->dailyAt('08:10')->withoutOverlapping()->onOneServer();
        // Weekly reminders to the owner of an overdue account, electronics, card or manager-session step.
        $schedule->command(SendOnboardingStepReminders::class)->dailyAt('08:12')->withoutOverlapping()->onOneServer();
        // "Welcome X to the team" goes to the department on the first day, not when the contract is saved.
        $schedule->command(SendNewColleagueWelcomes::class)->dailyAt('08:14')->withoutOverlapping()->onOneServer();
        $schedule->command(TrackRenewalJourneys::class)->dailyAt('21:45')->withoutOverlapping()->onOneServer();
        $schedule->command(DeactivateDepartedEmployees::class)->dailyAt('21:50')->withoutOverlapping()->onOneServer();
        // After the contract runs and departures: HR roles follow the org chart and running contracts.
        $schedule->command(SyncOrgRolesCommand::class)->dailyAt('21:55')->withoutOverlapping()->onOneServer();
        // Then the guard: records that still disagree are logged and HR Syria is told when the list changed (exits 1).
        $schedule->command(CheckEmployeeIntegrityCommand::class, ['--check' => true])->dailyAt('22:00')->withoutOverlapping()->onOneServer();

        // One reminder per leave request still waiting for its decision.
        $schedule->command(SendLeaveDecisionRemindersCommand::class)->dailyAt('08:05')->withoutOverlapping()->onOneServer();
        // Sunday: HR hears how many decided leaves still wait for "Seen by HR" (T3).
        $schedule->command(SendLeaveReviewDigestCommand::class)->weeklyOn(0, '08:10')->withoutOverlapping()->onOneServer();

        // The first days of a month: managers to approve last month's timesheets, HR to lock them.
        $schedule->command(SendAttendanceRemindersCommand::class)->dailyAt('08:15')->withoutOverlapping()->onOneServer();

        // People whose contract just started join the mail lists their rules match (pending, for the control panel).
        $schedule->command(QueueMailListStartersCommand::class)->dailyAt('08:20')->withoutOverlapping()->onOneServer();

        // A birthday on a weekend or holiday in the coming days asks the volunteer, once, to pick another day.
        $schedule->command(NotifyBirthdayConflictsCommand::class)->dailyAt('08:25')->withoutOverlapping()->onOneServer();

        // Critical positions with no holder: HR of the city and the direct manager (once per episode).
        $schedule->command(NotifyCriticalPositionsCommand::class)->dailyAt('07:40')->withoutOverlapping()->onOneServer();
        // A recruitment hire's account opens on the morning their contract starts.
        $schedule->command(OpenHireAccountsCommand::class)->dailyAt('07:00')->withoutOverlapping()->onOneServer();

        // The board: next week's meeting opened on Thursday afternoon (and checked each morning in
        // case the week has none), and the reminder the day before.
        $schedule->command(EnsureNextBoardMeetingCommand::class)->weeklyOn(4, '14:00')->withoutOverlapping()->onOneServer();
        $schedule->command(EnsureNextBoardMeetingCommand::class)->dailyAt('07:30')->withoutOverlapping()->onOneServer();
        $schedule->command(SendBoardMeetingRemindersCommand::class)->dailyAt('08:18')->withoutOverlapping()->onOneServer();

        // Recruitment (as the HR app ran it). Due position changes early, before the evening
        // contract runs read the seats; campaign windows every minute; the antivirus safety
        // net, offers past their answer date, interview reminders and rejection emails a down
        // queue held; retention dates and erasure requests at night.
        $schedule->command(ApplyDueRecruitmentRequests::class)->dailyAt('00:30')->onOneServer();
        $schedule->command(SyncRecruitmentCampaignStates::class)->everyMinute()->withoutOverlapping()->onOneServer();
        // M4: closed or expired campaigns rank their applications into the shortlist.
        $schedule->command(AutoShortlistRecruitmentCampaigns::class)->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command(ScanRecruitmentFiles::class)->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command(SendRecruitmentInterviewReminders::class)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command(ExpireRecruitmentJobOffers::class)->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command(RedispatchRecruitmentRejectionNotices::class)->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command(SweepRecruitmentRetention::class)->dailyAt('02:15')->withoutOverlapping()->onOneServer();
    }
}
