<?php

declare(strict_types=1);

use App\Notifications\Alerts\OversightDigestScanner;
use App\Notifications\Recipients\UserRecipients;
use Modules\Hr\Support\Notifications\NoticeRecipients;
use Modules\Inventory\Notifications\Alerts\HandoverUnacknowledgedScanner;
use Modules\Inventory\Notifications\Alerts\LicenseExpiringScanner;
use Modules\Inventory\Notifications\Alerts\TransferStuckScanner;
use Modules\Inventory\Notifications\Recipients\InventoryRecipients;
use Modules\MediaRequests\Notifications\Recipients\MediaRequestRecipients;
use Modules\Tracking\Notifications\Alerts\DataGapScanner;
use Modules\Tracking\Notifications\Alerts\DueSoonScanner;
use Modules\Tracking\Notifications\Alerts\EscalationScanner;
use Modules\Tracking\Notifications\Alerts\OffTrackIndicatorScanner;
use Modules\Tracking\Notifications\Alerts\OnHoldReminderScanner;
use Modules\Tracking\Notifications\Alerts\OverdueScanner;
use Modules\Tracking\Notifications\Alerts\ResponsibleInactiveScanner;
use Modules\Tracking\Notifications\Alerts\StalledScanner;
use Modules\Tracking\Notifications\Recipients\AccountRecipients;
use Modules\Tracking\Notifications\Recipients\DonorRecipients;
use Modules\Tracking\Notifications\Recipients\DonorReportRecipients;
use Modules\Tracking\Notifications\Recipients\FundingAgreementRecipients;
use Modules\Tracking\Notifications\Recipients\IndicatorRecipients;
use Modules\Tracking\Notifications\Recipients\LibraryIndicatorRecipients;
use Modules\Tracking\Notifications\Recipients\LocationOwnedRecipients;
use Modules\Tracking\Notifications\Recipients\ManagedRecipients;
use Modules\Tracking\Notifications\Recipients\MealCoverageRecipients;
use Modules\Tracking\Notifications\Recipients\MonthlyReportRecipients;
use Modules\Tracking\Notifications\Recipients\ProposalRecipients;
use Modules\Tracking\Notifications\Recipients\ReportRecipients;
use Modules\Tracking\Notifications\Recipients\ReportTemplateRecipients;
use Modules\Tracking\Notifications\Recipients\ResultRecipients;
use Modules\Tracking\Notifications\Recipients\RiskRecipients;
use Modules\Tracking\Notifications\Recipients\StrategyRecipients;
use Modules\Tracking\Notifications\Recipients\TaskRecipients;
use Modules\Tracking\Notifications\Recipients\TransferRecipients;

return [

    /*
    |--------------------------------------------------------------------------
    | Module recipient maps
    |--------------------------------------------------------------------------
    |
    | One entry per module, keyed by the access-control group whose
    | "{module}.view" permission a user must hold to hear about it. Each class
    | knows who is named on that module's records and which roles watch it.
    */
    'modules' => [
        'tasks' => TaskRecipients::class,
        'locations' => LocationOwnedRecipients::class,
        'programs' => ManagedRecipients::class,
        'annual-plans' => ManagedRecipients::class,
        'strategies' => StrategyRecipients::class,
        'risks' => RiskRecipients::class,
        'indicator-library' => LibraryIndicatorRecipients::class,
        'indicators' => IndicatorRecipients::class,
        'targets' => IndicatorRecipients::class,
        'results' => ResultRecipients::class,
        'reports' => ReportRecipients::class,
        'donors' => DonorRecipients::class,
        'proposals' => ProposalRecipients::class,
        'funding-agreements' => FundingAgreementRecipients::class,
        'transfers' => TransferRecipients::class,
        'accounts' => AccountRecipients::class,
        'access-management' => UserRecipients::class,
        'cities' => MealCoverageRecipients::class,
        'report-templates' => ReportTemplateRecipients::class,
        'monthly-reports' => MonthlyReportRecipients::class,
        'donor-reports' => DonorReportRecipients::class,
        'leaves' => NoticeRecipients::class,
        'recruitment' => NoticeRecipients::class,
        'media-requests' => MediaRequestRecipients::class,
        'inventory' => InventoryRecipients::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Open modules
    |--------------------------------------------------------------------------
    |
    | Modules whose sender picks every recipient from the record itself (HR's
    | leave and recruitment notices: the requester, their manager, city HR, an
    | approver). No view permission gates them, so RecipientFilter only
    | applies the mute, and everyone is offered the mute switch.
    */
    'open_modules' => ['leaves', 'recruitment', 'media-requests'],

    /*
    |--------------------------------------------------------------------------
    | View permissions
    |--------------------------------------------------------------------------
    |
    | The permission that gates a module's notifications when it is not
    | "{module}.view". A list means any one of them will do.
    */
    'view_permissions' => [
        'access-management' => 'access-management.manage-users',
        // A center is seen on its proposal's page: the register's own view,
        // or the delivery roles' view of a proposal the donor approved.
        'locations' => ['proposals.view', 'proposals.view-funded'],
        // Responsibles and program managers read the template from their
        // center, on the proposal page.
        'report-templates' => ['proposals.view', 'proposals.view-funded'],
        'monthly-reports' => 'reports.view',
        // Responsible people without it are exempted by DonorReportRecipients.
        'donor-reports' => 'funding-agreements.view',
        // A holder may have only view-own: they still hear about what they are handed.
        'inventory' => ['inventory.view-own', 'inventory.view-city', 'inventory.view-all'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Top roles
    |--------------------------------------------------------------------------
    |
    | Roles that also receive key (★) events and escalations.
    */
    'top_roles' => ['General Manager', 'Super Admin'],

    /*
    |--------------------------------------------------------------------------
    | Top-level position
    |--------------------------------------------------------------------------
    |
    | English title of the HR position (with no direct manager) whose holder is
    | above the program managers. They hear about a center's responsible
    | being appointed only when a program manager refuses it.
    */
    'top_level_position_title' => 'Chief Executive Officer',

    /*
    |--------------------------------------------------------------------------
    | Grouping window
    |--------------------------------------------------------------------------
    |
    | Same actor + same record + unread + within this many minutes → the new
    | event merges into the existing notification.
    */
    'grouping_window_minutes' => 5,

    /*
    |--------------------------------------------------------------------------
    | Scanner groups
    |--------------------------------------------------------------------------
    |
    | Scanner groups run by `notifications:scan {group}`.
    */
    'scanners' => [
        'frequent' => [DueSoonScanner::class, OverdueScanner::class, EscalationScanner::class, StalledScanner::class],
        'daily' => [OffTrackIndicatorScanner::class, DataGapScanner::class, OnHoldReminderScanner::class, ResponsibleInactiveScanner::class, OversightDigestScanner::class],
        // Inventory's own three, run twice a day by InventorySchedule.
        'inventory' => [HandoverUnacknowledgedScanner::class, TransferStuckScanner::class, LicenseExpiringScanner::class],
    ],

    /*
    |--------------------------------------------------------------------------
    | Desktop notification banners
    |--------------------------------------------------------------------------
    |
    | The icon on each module's banner (the same Heroicon the sidebar uses) and
    | the browser `php artisan notifications:banners` renders them with. The
    | rendered PNGs live in public/notification-banners and are committed.
    */
    'module_icons' => [
        'tasks' => 'clipboard-document-check',
        'locations' => 'building-office-2',
        'programs' => 'briefcase',
        'annual-plans' => 'calendar-days',
        'strategies' => 'chart-bar-square',
        'risks' => 'exclamation-triangle',
        'indicator-library' => 'book-open',
        'indicators' => 'variable',
        'targets' => 'flag',
        'results' => 'chart-bar',
        'reports' => 'document-chart-bar',
        'donors' => 'building-library',
        'proposals' => 'document-text',
        'funding-agreements' => 'banknotes',
        'transfers' => 'arrow-right-circle',
        'accounts' => 'credit-card',
        'access-management' => 'users',
        'cities' => 'map-pin',
        'report-templates' => 'clipboard-document-list',
        'monthly-reports' => 'document-check',
        'donor-reports' => 'inbox-stack',
        'leaves' => 'sun',
        'recruitment' => 'user-plus',
        'media-requests' => 'camera',
        'inventory' => 'tag',
        'system' => 'bell',
    ],

    'banner_browser' => env('NOTIFICATION_BANNER_BROWSER'),

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Housekeeping: read notifications and old activity are pruned daily.
    | Unread notifications are never pruned.
    */
    'retention' => [
        'read_notification_days' => 61,
        'activity_years' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Alert defaults
    |--------------------------------------------------------------------------
    |
    | Shipped defaults for every admin-editable setting (Admin → Notification
    | settings). Day counts are WORKING days. working_days uses ISO numbers:
    | 1 = Monday … 7 = Sunday.
    */
    'defaults' => [
        'working_days' => [7, 1, 2, 3, 4],
        'due_soon_days' => [7, 3, 1],
        'department_task_due_days' => 5,
        'overdue_repeat_days' => 3,
        'escalate_manager_after_days' => 5,
        'escalate_top_after_days' => 10,
        'escalation_catch_up_days' => 3,
        'stalled_task_in_progress_days' => 7,
        'stalled_task_under_review_days' => 3,
        'stalled_report_draft_days' => 7,
        'stalled_report_reviewed_days' => 5,
        'stalled_proposal_days' => 30,
        // How long before an active proposal ends Finance is told that its
        // agreement still has funds, so an extension can be asked for in
        // time (D-60, W-33). Working days, like every count here.
        'extension_lead_days' => 60,
        'off_track_pace_percent' => 80,
        // Working days after the end of its month a monthly report is due (contracts §13).
        'monthly_report_due_working_days' => 3,
        // Inventory (I18). Working days: a hand-over nobody confirmed (reminder, then the city's IT),
        // a transfer in transit. Calendar days before a licence ends: one alert per stage.
        'inventory_handover_unacknowledged_days' => 7,
        'inventory_handover_escalate_days' => 14,
        'inventory_transfer_stuck_days' => 14,
        'inventory_license_expiring_days' => [30, 7],
        'daily_brief_time' => '07:30',
        'weekly_digest_time' => '08:00',
        // Admin overrides per EventCatalog key: enabled, importance, extra oversight roles.
        'event_overrides' => [],
        // Default proposal reviewers (contracts §9): an HR position id per slot, never a person.
        'proposal_default_reviewers' => ['meal_manager' => null, 'finance_manager' => null, 'fundraising_manager' => null, 'ceo' => null],
    ],

];
