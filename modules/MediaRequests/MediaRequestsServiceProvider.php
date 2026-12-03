<?php

declare(strict_types=1);

namespace Modules\MediaRequests;

use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Modules\MediaRequests\Commands\BuildMediaPackIndexCommand;
use Modules\MediaRequests\Console\ImportSheetCommand;
use Modules\MediaRequests\Console\MediaRequestsSchedule;
use Modules\MediaRequests\Console\SendDeadlineRemindersCommand;
use Modules\MediaRequests\Console\SendReviewAlertsCommand;
use Modules\MediaRequests\Events\MediaRequestStepTaken;
use Modules\MediaRequests\Listeners\SendMediaRequestNotifications;
use Modules\MediaRequests\Support\Desk\MediaRequestsDestinations;
use Modules\MediaRequests\Support\HcPack;
use Modules\MediaRequests\Support\MediaTeam;

/**
 * The Media Requests module: staff ask the media team for design, photo,
 * video, LinkedIn posts and HC_PACK files, and a request is tracked from
 * approval to delivery. It depends on Modules\Core and app/ only.
 *
 * Pages are Livewire SFCs in the `media-requests::` namespace. Every file in
 * routes/ is one area and is loaded inside the auth + 2FA group.
 */
class MediaRequestsServiceProvider extends ServiceProvider
{
    /**
     * The module config under `media-requests`, and MediaTeam memoized per
     * request or job (scoped, so a queue worker reads fresh data each job).
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config/media-requests.php', 'media-requests');
        $this->app->scoped(MediaTeam::class);
        $this->app->scoped(HcPack::class);
    }

    public function boot(): void
    {
        $this->registerResources();
        $this->registerDesk();
        $this->commands([BuildMediaPackIndexCommand::class]);
        $this->registerNotifications();

        if (! $this->app->routesAreCached()) {
            $this->loadAreaRoutes();
        }
    }

    /**
     * Migrations, the view namespace and the Livewire page namespace.
     */
    private function registerResources(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadViewsFrom(__DIR__.'/resources/views', 'media-requests');
        Livewire::addNamespace('media-requests', viewPath: __DIR__.'/resources/views/pages');
    }

    /**
     * The module's sidebar pages, read by App\Support\Desk\Destinations through the module registry.
     */
    private function registerDesk(): void
    {
        $this->app->make(ModuleRegistry::class)->addDestinations(MediaRequestsDestinations::class);
    }

    /**
     * Notices for every workflow step, and the scheduled reminders.
     */
    private function registerNotifications(): void
    {
        Event::listen(MediaRequestStepTaken::class, SendMediaRequestNotifications::class);
        $this->commands([SendDeadlineRemindersCommand::class, SendReviewAlertsCommand::class, ImportSheetCommand::class]);
        $this->app->make(ModuleRegistry::class)->addSchedule(MediaRequestsSchedule::class);
    }

    /**
     * Each routes/*.php file holds one area's pages.
     */
    private function loadAreaRoutes(): void
    {
        $files = glob(__DIR__.'/routes/*.php') ?: [];

        Route::middleware(['web', 'auth', EnsureTwoFactorIsEnabled::class])->group(function () use ($files): void {
            foreach ($files as $file) {
                require $file;
            }
        });
    }
}
