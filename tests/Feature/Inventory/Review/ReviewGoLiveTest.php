<?php

use App\Models\Activity;
use App\Models\Permission;
use App\Models\UserNotification;
use Carbon\CarbonImmutable;
use Database\Seeders\Inventory\InventoryCategorySeeder;
use Illuminate\Support\Facades\Artisan;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Custody;
use Modules\Inventory\Notifications\Alerts\HandoverUnacknowledgedScanner;

/*
| I19 go-live review: what the first weeks of scans do to the custodies the
| import (I10) writes. Fixture data is invented.
*/

it('I19-M2: custodies imported from a tab without a hand-over date never escalate to the IT staff', function () {
    $this->seed(InventoryCategorySeeder::class);

    $city = Activity::withoutRecording(function (): City {
        $city = City::factory()->create(['name_en' => 'Aleppo', 'slug' => 'ALP']);
        Center::factory()->create(['name_en' => 'Alpha Center', 'name_ar' => 'مركز ألفا', 'city_id' => $city->id]);
        Program::factory()->create(['name' => 'Alpha Program', 'code' => 'ALPHA']);
        Department::factory()->create(['name' => 'Media']);
        Employee::factory()->create(['first_name_en' => 'Test Holder', 'last_name_en' => 'One', 'city_id' => $city->id]);
        Employee::factory()->count(2)->create(['first_name_en' => 'Twin', 'last_name_en' => 'Name', 'city_id' => $city->id]);

        return $city;
    });

    $actor = Activity::withoutRecording(function (): User {
        $user = User::factory()->create();

        foreach (['inventory.import', 'inventory.manage', 'inventory.assign', 'inventory.view-all'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->fresh();
    });

    $it = Activity::withoutRecording(function () use ($city): User {
        $user = User::factory()->create(['employee_id' => Employee::factory()->create(['city_id' => $city->id])->id]);
        $user->givePermissionTo(Permission::findOrCreate('inventory.assign', 'web'));
        $user->givePermissionTo(Permission::findOrCreate('inventory.view-city', 'web'));

        return $user->fresh();
    });

    $importedAt = CarbonImmutable::parse('2026-12-01 09:00');
    $this->travelTo($importedAt);

    $code = Artisan::call('inventory:import', ['tab' => 'Aleppo', 'csv' => base_path('tests/Fixtures/Inventory/city-tab.csv'), '--as' => $actor->email]);

    $employeeCustodies = Custody::query()->open()->where('holder_type', HolderType::Employee->value)->get();

    expect($code)->toBe(0)
        ->and($employeeCustodies)->not->toBeEmpty()
        // The tab has no hand-over date column: the custody is dated at the import run.
        ->and($employeeCustodies->first()->handed_at->toDateString())->toBe('2026-12-01');

    for ($day = 1; $day <= 40; $day++) {
        $this->travelTo($importedAt->addDays($day));
        app(HandoverUnacknowledgedScanner::class)->scan(CarbonImmutable::now());
    }

    // Neither user holds a device: whatever reached them is an escalation.
    $escalations = UserNotification::query()->forUser($actor)->count() + UserNotification::query()->forUser($it)->count();

    expect($escalations)->toBe(0);
});
