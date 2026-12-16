<?php

namespace App\Providers;

use App\Actions\Fortify\DisableTwoFactorAuthenticationUnlessRequired;
use App\Console\PlatformSchedule;
use App\Enums\Locale;
use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Models\NotificationPreference;
use App\Models\Role;
use App\Notifications\Alerts\NotificationSettings;
use App\Notifications\Delivery\MinishlinkPushClient;
use App\Notifications\Delivery\NotificationPreferenceGate;
use App\Notifications\Delivery\PushClient;
use App\Policies\UserPolicy;
use App\Support\Access\AccessScope;
use App\Support\Access\RoleAliases;
use App\Support\ActivityScope;
use App\Support\Blaze\NonFoldingBlazeManager;
use App\Support\Desk\Destinations;
use App\Support\Desk\PageCards;
use App\Support\Desk\Panels;
use App\Support\Desk\Shortcuts;
use App\Support\Modules\ModuleRegistry;
use App\Support\RouteSlugs;
use App\Support\Timeline\ActivityTimelineSource;
use App\Support\Timeline\EmployeeTimelineTab;
use App\Support\WorkItems\NeedsWorkItems;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\DevCommands;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Livewire\Blaze\Blaze;
use Livewire\Blaze\BlazeManager;
use Livewire\Component;
use Livewire\Livewire;
use LogicException;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\Course;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Education;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Experience;
use Modules\Hr\Models\Folder;
use Modules\Hr\Models\LeaveRequest;
use Modules\Hr\Models\News;
use Modules\Hr\Models\Position;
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
use Modules\Tracking\Models\ReportTemplate;
use Modules\Tracking\Models\Result;
use Modules\Tracking\Models\Risk;
use Modules\Tracking\Models\RiskLibrary;
use Modules\Tracking\Models\StrategicPillar;
use Modules\Tracking\Models\Strategy;
use Modules\Tracking\Models\Supervision;
use Modules\Tracking\Models\Task;
use Modules\Tracking\Models\TransfersTracking;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->disableDebugInProduction();

        // One instance per request or job, so queue workers never hold stale values.
        $this->app->scoped(NotificationSettings::class);
        $this->app->scoped(RouteSlugs::class);
        $this->app->scoped(RoleAliases::class);
        $this->app->scoped(AccessScope::class);
        // The Desk's catalogues are asked many times per page (sidebar, Ask, cards, tabs, drops): built once per request.
        $this->app->scoped(Destinations::class);
        $this->app->scoped(Panels::class);
        $this->app->scoped(Shortcuts::class);
        $this->app->scoped(PageCards::class);
        // What each module adds to the sidebar and the Desk, registered once from its own ServiceProvider.
        $this->app->singleton(ModuleRegistry::class);
        // Notification settings are read once per request or job, never across jobs.
        $this->app->scoped(NotificationPreferenceGate::class);
        $this->app->bind(PushClient::class, MinishlinkPushClient::class);

        $this->registerDevCommands();

        $this->configureFortifyActions();

        // Blaze compiles components into plain functions but never folds them (see NonFoldingFolder).
        $this->app->singleton(BlazeManager::class, NonFoldingBlazeManager::class);
    }

    /**
     * Debug error pages show code, SQL with its bindings, file paths and
     * request data, so production never renders them, even when
     * APP_DEBUG=true slips into the live .env. This runs in register(), before
     * any provider boots, so an error thrown during boot is covered too.
     *
     * The misconfiguration is logged once a day rather than on every request;
     * a cache failure falls back to logging, never to breaking the request.
     */
    protected function disableDebugInProduction(): void
    {
        if (! $this->app->isProduction() || ! config('app.debug')) {
            return;
        }

        config(['app.debug' => false]);

        $this->app->booted(function (): void {
            if (rescue(fn (): bool => Cache::add('security.debug-forced-off', true, now()->addDay()), true, report: false)) {
                Log::critical('APP_DEBUG=true is set in production; debug mode was forced off. Set APP_DEBUG=false in the live .env.');
            }
        });
    }

    /**
     * Production is served over HTTPS only (see RedirectToHttps), so every
     * URL it generates is https: pages, assets, the Livewire endpoints and the
     * links in emails sent from queued jobs, even when APP_URL was copied from
     * a local http:// .env. That misconfiguration is logged once a day, like
     * APP_DEBUG above; a cache failure falls back to logging.
     */
    protected function configureHttps(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        URL::forceHttps();

        if (str_starts_with((string) config('app.url'), 'https://')) {
            return;
        }

        if (rescue(fn (): bool => Cache::add('security.app-url-not-https', true, now()->addDay()), true, report: false)) {
            Log::critical('APP_URL does not start with https:// in production; generated links were forced to https. Set APP_URL=https://... in the live .env.');
        }
    }

    /**
     * `php artisan dev` also runs the scheduler, so notification alerts,
     * digests and snooze wake-ups fire locally exactly as they will in
     * production (where cron runs schedule:run every minute).
     */
    protected function registerDevCommands(): void
    {
        DevCommands::artisan('schedule:work', 'scheduler');
        DevCommands::artisan('queue:listen ai --queue=ai --tries=1 --timeout=0', 'ai-queue');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configurePretendToday();
        $this->configureFactories();
        $this->configurePolicies();
        $this->configureHttps();
        $this->configureMorphMap();
        $this->configureLivewire();
        $this->configureRateLimiting();
        $this->configureDateLocale();
        $this->configureBlaze();
        $this->configureTimeline();
        $this->configureSchedule();
        $this->configureNotificationDelivery();
    }

    /**
     * A saved notification preference counts at once for the rest of the
     * request or job that saved it.
     */
    protected function configureNotificationDelivery(): void
    {
        NotificationPreference::saved(fn (NotificationPreference $preference) => app(NotificationPreferenceGate::class)->forget($preference->user_id));
    }

    /**
     * The one place a background job reaches the scheduler (roadmap 4.13):
     * the platform's own jobs, then every module's, each listed in a
     * ScheduleSource. They are applied once every provider has booted, so a
     * module that registers late is still read.
     */
    protected function configureSchedule(): void
    {
        $this->app->make(ModuleRegistry::class)->addSchedule(PlatformSchedule::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $this->app->booted(function () use ($schedule): void {
                foreach ($this->app->make(ModuleRegistry::class)->scheduleSources() as $source) {
                    $source->schedule($schedule);
                }
            });
        });
    }

    /**
     * The platform's own share of an employee's timeline: the profile tab and
     * what the activity log says about the person, and the Desk's Needs you
     * as a source of the "Waiting on me" page. Modules add their sources from
     * their own providers.
     */
    protected function configureTimeline(): void
    {
        $modules = $this->app->make(ModuleRegistry::class);
        $modules->addEmployeeTabs(EmployeeTimelineTab::class);
        $modules->addTimeline(ActivityTimelineSource::class);
        $modules->addWorkItems(NeedsWorkItems::class);
    }

    /**
     * The shared shell renders hundreds of small anonymous components per page
     * (sidebar items, pins, icons, table cells, buttons). Blaze compiles them
     * into plain PHP functions; folding stays off (NonFoldingBlazeManager).
     */
    protected function configureBlaze(): void
    {
        $optimize = Blaze::optimize()
            ->in(resource_path('views/components'))
            ->in(base_path('modules/Tracking/resources/views/components'))
            ->in(base_path('modules/Hr/resources/views/components'));

        // Compiled components do not receive View::share() variables (the $errors bag), and a compiled
        // file only defines a function, so an @include of it prints nothing: those stay plain Blade.
        foreach (self::BladeOnlyComponents as $file) {
            $optimize->in(base_path($file), compile: false);
        }
    }

    /**
     * Component files Blaze must not compile: they read the shared `$errors`
     * or are pulled in with @include instead of an <x-...> tag. A new
     * component file that does either belongs here too.
     *
     * @var list<string>
     */
    private const array BladeOnlyComponents = [
        'resources/views/components/desk/side-personal.blade.php',
        'resources/views/components/button/_element.blade.php',
        'modules/Hr/resources/views/components/recruitment/careers-layout.blade.php',
        'modules/Hr/resources/views/components/recruitment/request-keywords.blade.php',
        'modules/Hr/resources/views/components/field/error.blade.php',
        'modules/Hr/resources/views/components/field/input.blade.php',
        'modules/Hr/resources/views/components/field/select.blade.php',
        'modules/Tracking/resources/views/components/proposals/_logframe-copy-modal.blade.php',
        'resources/views/components/ui/form-file.blade.php',
        'resources/views/components/ui/form-input.blade.php',
        'resources/views/components/ui/form-section.blade.php',
        'resources/views/components/ui/form-segmented.blade.php',
        'resources/views/components/ui/form-select.blade.php',
        'resources/views/components/ui/form-textarea.blade.php',
        'modules/Tracking/resources/views/components/funding/agreement-modal.blade.php',
        'modules/Tracking/resources/views/components/monthly-reports/_beneficiary-kind-name.blade.php',
        'modules/Tracking/resources/views/components/monthly-reports/line-entry.blade.php',
        'modules/Tracking/resources/views/components/monthly-reports/line-row.blade.php',
        'modules/Tracking/resources/views/components/centers/sector-picker.blade.php',
        'modules/Tracking/resources/views/components/proposals/form-modal.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-activity-editor.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-activity-row.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-blocks.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-blocks-foot.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-level.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-board.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-box.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-matrix.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-modals.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-node.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-picker.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-risks.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-tab-panel.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-tabs.blade.php',
        'modules/Tracking/resources/views/components/proposals/_framework-task.blade.php',
        'modules/Tracking/resources/views/components/proposals/partner-picker.blade.php',
        'modules/Tracking/resources/views/components/admin/_supervision-card.blade.php',
        'modules/Tracking/resources/views/components/tasks/add-task-modal.blade.php',
        'modules/Tracking/resources/views/components/tasks/composer.blade.php',
    ];

    /**
     * Keep the Syrian month names whenever the app locale changes, not only
     * when SetLocale runs: Livewire re-applies the locale while it renders
     * components, and Carbon's own LocaleUpdated listener then resets dates
     * to plain "ar" (نوفمبر instead of تشرين الثاني). This listener is
     * registered after Carbon's, so it has the last word.
     */
    protected function configureDateLocale(): void
    {
        Event::listen(LocaleUpdated::class, function (LocaleUpdated $event): void {
            $carbonLocale = (Locale::tryFrom($event->locale) ?? Locale::English)->carbonLocale();

            Carbon::setLocale($carbonLocale);
            CarbonImmutable::setLocale($carbonLocale);
        });
    }

    /**
     * Livewire re-runs only its own list of route middleware (auth and
     * authorization) on update requests. The two-factor requirement joins it,
     * so a component rendered on a page that requires two-factor cannot be
     * driven by someone who still has to turn it on. Components rendered on
     * the security page itself (the layout's notification bell, say) carry
     * that page's route instead, so every hydrated component outside the
     * enrolment set is checked as well.
     */
    protected function configureLivewire(): void
    {
        Livewire::addPersistentMiddleware([EnsureTwoFactorIsEnabled::class]);

        Livewire::listen('hydrate', function (mixed $component): void {
            if ($component instanceof Component) {
                EnsureTwoFactorIsEnabled::guardLivewireComponent($component);
            }
        });

        // Every wire:click/wire:model/etc in the app posts to this single
        // endpoint, so it's the highest-value target for a volumetric
        // (resource-exhaustion) attack. Persistent middleware only re-applies
        // middleware already present on the page route being driven, so it
        // can't rate limit the endpoint itself; the update route has to be
        // throttled directly instead. $path keeps Livewire's obfuscated,
        // per-install endpoint path rather than hardcoding it.
        Livewire::setUpdateRoute(fn ($handle, $path) => Route::post($path, $handle)
            ->middleware(['throttle:livewire']));

        $this->prefetchNavigateLinksOnHover();
    }

    /**
     * Every `wire:navigate` link in a Blade view compiles as
     * `wire:navigate.hover`: Livewire starts fetching the page once the
     * pointer rests on the link (or it takes focus) for 60 ms, so the page
     * is usually there by the time the click lands (user decision
     * 2026-11-10, "every click like thunder"). Done once here instead of
     * in hundreds of views; a link that already names a modifier is left
     * alone. On My desk, desk-tabs.js stops Livewire's hover fetch for
     * links that open as Desk tabs and warms the tab's frame instead.
     */
    protected function prefetchNavigateLinksOnHover(): void
    {
        Blade::precompiler(fn (string $template): string => preg_replace('/(\swire:navigate)(?![\w.:-])/', '$1.hover', $template) ?? $template);
    }

    /**
     * Fortify's own "disable two-factor" endpoint cannot switch it off for a
     * role that requires it; half-finished set-ups are still cleared.
     */
    protected function configureFortifyActions(): void
    {
        $this->app->bind(DisableTwoFactorAuthentication::class, DisableTwoFactorAuthenticationUnlessRequired::class);
    }

    /**
     * Rate limiters shared across the app (outside Fortify's own auth
     * limiters, which live in FortifyServiceProvider).
     *
     * Keyed by user id where available, falling back to IP for guests, so an
     * office sharing one IP never throttles each other the way a plain
     * per-IP limit would.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('livewire', fn (Request $request) => Limit::perMinute(180)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        // On the whole `web` group (see bootstrap/app.php): the login page
        // and the other pages a signed-out visitor can reach had no limit,
        // so one machine could request them without end. Signed-in people
        // are not counted here; an office behind one IP stays far below 300
        // signed-out requests a minute.
        RateLimiter::for('guest', fn (Request $request) => $request->user() === null
            ? Limit::perMinute(300)->by('guest:'.$request->ip())
            : Limit::none());

        // File download/preview routes had no limiter at all: a signed-in
        // user (or a hijacked session) could otherwise script sequential
        // requests to exfiltrate every attachment in the system.
        RateLimiter::for('files', fn (Request $request) => Limit::perMinute(60)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        RateLimiter::for('locale', fn (Request $request) => Limit::perMinute(10)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        // POST /desk/items: "Add to desk" from a page, a Desk tab or the Ask
        // bar. Someone arranging their Desk adds a few things in a row, so it
        // allows more than the locale switch while still stopping a script.
        RateLimiter::for('desk', fn (Request $request) => Limit::perMinute(60)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        // POST /broadcasting/auth: a page authorizes its one private channel
        // once per load (and on a reconnect), so 30 a minute is far above
        // real use while stopping a script from hammering it.
        RateLimiter::for('broadcasting', fn (Request $request) => Limit::perMinute(30)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        // POST/DELETE /push/*: a page subscribes after a click and re-reports
        // its subscription once per load, so 30 a minute is far above real use.
        RateLimiter::for('push', fn (Request $request) => Limit::perMinute(30)->by(
            (string) ($request->user()->id ?? $request->ip()),
        ));

        // POST /push/renew: signed out, so by IP. A browser rotates a
        // subscription rarely; 10 a minute stops guessing at endpoints.
        RateLimiter::for('push-renew', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));

        // The resend endpoint used a flat, IP-only throttle: a distributed
        // caller could spam resends for one still-authenticating login from
        // many IPs. Stacked with a per-IP limit so a single IP can't spam
        // resends across many guest sessions either.
        RateLimiter::for('email-two-factor-resend', fn (Request $request) => [
            Limit::perMinute(2)->by('minute:'.$request->session()->get('login.id')),
            Limit::perHour(10)->by('hour:'.$request->session()->get('login.id')),
            Limit::perMinute(5)->by($request->ip()),
        ]);
    }

    /**
     * Map every polymorphic type this application stores.
     *
     * Every morph column — `plan_indicators.source_type`, `media.mediable_type`
     * and `tasks.source_type` — is VARCHAR(50), so short keys are stored rather
     * than fully qualified class names.
     *
     * enforceMorphMap() is global: any model on either side of ANY morph must
     * appear here or getMorphClass() throws ClassMorphViolationException.
     * `annual_plan` and `proposal` are the sources a target can be committed
     * in; `proposal`, `proposal_location`, `proposal_status_note` and
     * `donor_report` are owners a file can be attached to; `proposal`,
     * `proposal_location`, `program` and `department` are the sources a task
     * can be raised against; `user` is the model side of
     * spatie/laravel-permission's `model_has_roles`/`model_has_permissions`
     * polymorphic pivots and the notifiable side of the inbox; `role` is the
     * subject of role and permission changes in the audit trail. Every model
     * activity is recorded against (see App\Notifications\TracksActivity) is
     * mapped too, because `activities.subject_type` and
     * `notifications.subject_type` store these keys. `city` and `center` are
     * what an HR news item can be about (`news.newsable_type`); `employee` is
     * what a note on an employee profile is about (`notes.subject_type`).
     * `education`, `experience`, `course`, `folder` and `news` own, with
     * `employee`, the files `hub:move-hr-media` copies into `media`.
     */
    protected function configureMorphMap(): void
    {
        Relation::enforceMorphMap([
            'annual_plan' => AnnualPlan::class,
            'proposal' => Proposal::class,
            'proposal_status_note' => ProposalStatusNote::class,
            'program' => Program::class,
            'department' => Department::class,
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
    }

    /**
     * Models live in app/Models, modules/Core/Models and
     * modules/Tracking/Models, while every factory stays in
     * database/factories. Laravel only guesses names for App\Models, so both
     * directions are resolved by class basename here.
     */
    protected function configureFactories(): void
    {
        Factory::guessFactoryNamesUsing(function (string $modelName): string {
            $factory = 'Database\\Factories\\'.class_basename($modelName).'Factory';

            if (! is_a($factory, Factory::class, true)) {
                throw new LogicException("No factory [{$factory}] for [{$modelName}].");
            }

            return $factory;
        });

        Factory::guessModelNamesUsing(function (Factory $factory): string {
            $model = substr(class_basename($factory), 0, -strlen('Factory'));

            foreach (['App\\Models\\', 'Modules\\Core\\Models\\', 'Modules\\Tracking\\Models\\', 'Modules\\Hr\\Models\\', 'Modules\\MediaRequests\\Models\\'] as $namespace) {
                if (is_a($namespace.$model, Model::class, true)) {
                    return $namespace.$model;
                }
            }

            throw new LogicException("No model [{$model}] for [".$factory::class.'].');
        });
    }

    /**
     * User moved to Modules\Core\Models, where Laravel's policy guess no
     * longer finds App\Policies\UserPolicy. The activity log opens to whoever
     * may read at least one of its areas (ActivityScope). The Cities page
     * opens to whoever may see one of its parts: the coverage map and
     * officers (cities.view) or HR's city fields (project-basics.view). The
     * Centers page likewise opens to whoever may see the proposal centers
     * (viewAny ProposalLocation) or HR's facts on the centers (centers.view).
     */
    protected function configurePolicies(): void
    {
        Gate::policy(User::class, UserPolicy::class);
        Gate::define('open-activity-log', fn (User $user): bool => ActivityScope::allows($user));
        Gate::define('open-cities', fn (User $user): bool => $user->can('cities.view') || $user->can('project-basics.view'));
        Gate::define('open-centers', fn (User $user): bool => $user->can('viewAny', ProposalLocation::class) || $user->can('centers.view'));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        // Turns three silent classes of bug into loud failures outside
        // production: lazy loading (N+1), mass assignment that quietly discards
        // attributes, and reading an attribute that was never retrieved.
        Model::shouldBeStrict(! app()->isProduction());

        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Outside production, APP_PRETEND_TODAY (Y-m-d) moves "today" for the
     * whole app, keeping the clock time, so month-based flows (annual plan
     * monthly updates) can be tried before their month comes. Off when empty.
     */
    private function configurePretendToday(): void
    {
        $pretend = config('app.pretend_today');

        if ($this->app->isProduction() || $this->app->runningUnitTests() || ! is_string($pretend) || $pretend === '') {
            return;
        }

        $now = CarbonImmutable::parse($pretend)->setTimeFrom(CarbonImmutable::now());
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);

        // File sessions expire by the file's real modified time, which the moved clock reads as months old:
        // every login was dropped (419). Database sessions stamp last_activity with the same moved clock.
        if (config('session.driver') === 'file') {
            config(['session.driver' => 'database']);
        }

        // Livewire deletes temporary uploads older than 24 hours by the file's real time: with the clock
        // moved, a file uploaded a second ago looked months old and was deleted before it was saved.
        config(['livewire.temporary_file_upload.cleanup' => false]);

        $this->keepPretendTodayCacheApart($now->toDateString());
    }

    /**
     * Gives each pretend date its own file-cache folder.
     *
     * Cache entries carry an expiry stamped by the moved clock. Left in the
     * shared folder they outlive the real clock by months once the pretend
     * date is cleared: the Livewire rate-limit counter never reset, reached
     * its cap, and every Livewire request was refused with a 429 (2026-11-13).
     */
    protected function keepPretendTodayCacheApart(string $pretendDate): void
    {
        config(['cache.stores.file.path' => storage_path('framework/cache/pretend-'.$pretendDate)]);
    }
}
