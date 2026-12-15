<?php

declare(strict_types=1);

namespace Modules\Inventory;

use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Modules\Inventory\Support\Desk\InventoryDestinations;

/**
 * The Inventory module: the organisation's devices and equipment, who holds
 * them and what state they are in.
 *
 * Pages are Livewire SFCs in the `inventory::` namespace. Every file in
 * routes/ is one area and is loaded inside the auth + 2FA group.
 */
class InventoryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->registerResources();
        $this->registerDesk();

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
        $this->loadViewsFrom(__DIR__.'/resources/views', 'inventory');
        Livewire::addNamespace('inventory', viewPath: __DIR__.'/resources/views/pages');
    }

    /**
     * What the module offers the hub through the module registry: its sidebar
     * pages (App\Support\Desk\Destinations).
     */
    private function registerDesk(): void
    {
        $this->app->make(ModuleRegistry::class)->addDestinations(InventoryDestinations::class);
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
