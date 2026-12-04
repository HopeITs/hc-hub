<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Modules\Hr\Models\Position;

/*
| positions:incomplete lists the positions the form cannot save (no
| responsibilities or qualifications), reads only, and exports the list.
*/

test('it lists only active positions missing a field and writes nothing', function () {
    Position::factory()->create(['title_en' => 'Complete', 'responsibilities' => 'Teach', 'qualifications' => 'Degree']);
    $empty = Position::factory()->create(['title_en' => 'Empty both', 'responsibilities' => '', 'qualifications' => '']);
    $blank = Position::factory()->create(['title_en' => 'Blank duties', 'responsibilities' => '   ', 'qualifications' => 'Degree']);
    Position::factory()->create(['title_en' => 'Old', 'is_active' => false, 'responsibilities' => '', 'qualifications' => '']);
    $before = $empty->fresh()->updated_at;

    $this->artisan('positions:incomplete')
        ->expectsOutputToContain('Empty both')
        ->expectsOutputToContain('Blank duties')
        ->doesntExpectOutputToContain('Complete')
        ->doesntExpectOutputToContain('Old')
        ->expectsOutputToContain('2 position(s)')
        ->assertSuccessful();

    $this->artisan('positions:incomplete --inactive')->expectsOutputToContain('Old')->assertSuccessful();

    expect($empty->fresh()->updated_at->equalTo($before))->toBeTrue()
        ->and($blank->fresh()->responsibilities)->toBe('   ');
});

test('it exports the list and says so when nothing is missing', function () {
    Storage::fake('local');
    Position::factory()->create(['title_en' => 'Empty both', 'responsibilities' => '', 'qualifications' => '']);

    $this->artisan('positions:incomplete --export=reports/incomplete.xlsx')->assertSuccessful();
    Storage::disk('local')->assertExists('reports/incomplete.xlsx');

    Position::query()->update(['responsibilities' => 'Teach', 'qualifications' => 'Degree']);
    $this->artisan('positions:incomplete')->expectsOutputToContain('Every position has')->assertSuccessful();
    expect(Artisan::output())->toBeString();
});
