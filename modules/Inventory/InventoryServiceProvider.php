<?php

declare(strict_types=1);

namespace Modules\Inventory;

use App\Http\Middleware\EnsureTwoFactorIsEnabled;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Checklists\EquipmentRegister;
use Modules\Inventory\Console\Commands\ImportAssets;
use Modules\Inventory\Console\Commands\ImportLicenses;
use Modules\Inventory\Console\Commands\ImportSims;
use Modules\Inventory\Console\Commands\MigrateEmployeeItems;
use Modules\Inventory\Console\InventorySchedule;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Audit;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Models\Disposal;
use Modules\Inventory\Models\License;
use Modules\Inventory\Models\SimLine;
use Modules\Inventory\Models\SimPlan;
use Modules\Inventory\Models\Transfer;
use Modules\Inventory\Support\AssetAccess;
use Modules\Inventory\Support\Desk\InventoryDestinations;
use Modules\Inventory\Support\Desk\InventoryPanels;
use Modules\Inventory\Support\Desk\InventoryQueues;
use Modules\Inventory\Support\Hr\ChecklistEquipment;
use Modules\Inventory\Support\Hr\EmployeeEquipmentTab;
use Modules\Inventory\Support\Inbox\DisposalDecisionWorkItems;
use Modules\Inventory\Support\Inbox\HandoverWorkItems;
use Modules\Inventory\Support\Inbox\IncomingTransferWorkItems;
use Modules\Inventory\Support\Inbox\InventorySubjectLinks;
use Modules\Inventory\Support\Inbox\OpenAuditWorkItems;
use Modules\Inventory\Support\Search\AssetSearchSource;
use Modules\Inventory\Support\Search\SimLineSearchSource;
use Modules\Inventory\Support\Timeline\CustodyTimelineSource;

/**
 * The Inventory module: the organisation's devices and equipment, who holds
 * them and what state they are in.
 *
 * Pages are Livewire SFCs in the `inventory::` namespace. Every file in
 * routes/ is one area and is loaded inside the auth + 2FA group. Policies for
 * Modules\Inventory\Models\* are found by Laravel's own guess
 * (Modules\Inventory\Policies\{Model}Policy), as in Hr.
 */
class InventoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AssetAccess::class);
        $this->app->scoped(InventoryQueues::class);
        $this->app->bind(EquipmentRegister::class, ChecklistEquipment::class);
    }

    public function boot(): void
    {
        $this->registerResources();
        $this->registerMorphKeys();
        $this->registerCoreBridge();
        $this->registerDesk();

        if ($this->app->runningInConsole()) {
            $this->commands([ImportAssets::class, ImportSims::class, ImportLicenses::class, MigrateEmployeeItems::class]);
        }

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
     * The module's keys in the (enforced) morph map, beside the ones the app
     * and Hr list: activity records its subject by this alias.
     */
    private function registerMorphKeys(): void
    {
        Relation::morphMap([
            'inventory_asset' => Asset::class,
            'inventory_sim_plan' => SimPlan::class,
            'inventory_sim_line' => SimLine::class,
            'inventory_license' => License::class,
            'inventory_transfer' => Transfer::class,
            'inventory_audit' => Audit::class,
            'inventory_disposal' => Disposal::class,
        ]);
    }

    /**
     * Inventory's side of the Hr models (contracts §3), so Hr does not
     * depend on Inventory.
     */
    private function registerCoreBridge(): void
    {
        Employee::resolveRelationUsing('inventoryAssets', fn (Employee $employee): HasMany => $employee->hasMany(Asset::class, 'employee_id'));
        Employee::resolveRelationUsing('inventoryCustodies', fn (Employee $employee): HasMany => $employee->hasMany(Custody::class, 'employee_id'));
    }

    /**
     * What the module offers the hub through the module registry: its sidebar
     * pages (App\Support\Desk\Destinations), its Desk panel, what waits on a
     * person (the "Waiting on me" page), what Ask can find, an employee's
     * timeline, and where its records lead from a notification
     * (App\Notifications\SubjectLinks), and the alert scanners' schedule.
     */
    private function registerDesk(): void
    {
        $modules = $this->app->make(ModuleRegistry::class);

        $modules->addDestinations(InventoryDestinations::class);
        $modules->addDeskPanels(InventoryPanels::class);
        $modules->addSubjectLinks(InventorySubjectLinks::class);
        $modules->addEmployeeTabs(EmployeeEquipmentTab::class);
        $modules->addWorkItems(HandoverWorkItems::class);
        $modules->addWorkItems(IncomingTransferWorkItems::class);
        $modules->addWorkItems(DisposalDecisionWorkItems::class);
        $modules->addWorkItems(OpenAuditWorkItems::class);
        $modules->addSearch(AssetSearchSource::class);
        $modules->addSearch(SimLineSearchSource::class);
        $modules->addTimeline(CustodyTimelineSource::class);
        $modules->addSchedule(InventorySchedule::class);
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
