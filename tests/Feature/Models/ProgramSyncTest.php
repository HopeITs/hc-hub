<?php

use App\Http\Middleware\SyncProgramsFromHr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Program;
use Modules\Core\Models\Program as HrProgram;
use Modules\Tracking\Models\ProposalLocation;
use Symfony\Component\HttpFoundation\Response;

/**
 * Since W-34b (D-68) tracking owns the programs. The sync that used to mirror
 * HR's table creates nothing any more: all it still does is follow HR's
 * Program Manager position, because a manager is an HR employee.
 */
test('syncing creates no program, however many HR has', function () {
    insertHrProgram('Hope Center');
    insertHrProgram('CYG', isActive: false);

    Program::syncFromHr();

    expect(Program::query()->orderBy('id')->get()->pluck('name', 'id')->all())->toBe([
        $hopeId => 'Hope Center',
        $cygId => 'CYG',
    ])->and(Program::query()->whereNotNull('strategy_id')->orWhereNotNull('manager_id')->count())->toBe(0);
})->skip('Obsolete since one database (A2): Program::syncFromHr and the SyncProgramsFromHr middleware are gone; programs are Core rows loaded by hub:import-hr.');

test('syncing mirrors the hr program manager, including a change of holder or a vacated seat', function () {
    $department = insertHrDepartment();
    $changedId = insertHrProgram('Study Zone');
    $vacatedId = insertHrProgram('Sha8er');
    $untouchedId = insertHrProgram('Hope Center');
    $newManager = insertHrEmployee();
    $oldManager = insertHrEmployee(firstNameEn: 'Lina');
    $local = insertHrEmployee(firstNameEn: 'Omar');
    insertHrContract($newManager, insertHrPosition($department, 'Program Manager', $changedId));
    insertHrPosition($department, 'Program Manager', $vacatedId);
    foreach ([$changedId => $oldManager, $vacatedId => $oldManager, $untouchedId => $local] as $id => $manager) {
        DB::table('programs')->insert(['id' => $id, 'manager_id' => $manager, 'created_at' => now(), 'updated_at' => now()]);
    }

    Program::syncFromHr();

    expect(Program::query()->pluck('manager_id', 'id')->all())->toEqual([
        $changedId => $newManager,
        $vacatedId => null,
        $untouchedId => $local,
    ]);
})->skip('Obsolete since one database (A2): Program::syncFromHr and the SyncProgramsFromHr middleware are gone; programs are Core rows loaded by hub:import-hr.');

test('syncing refreshes a renamed program but keeps its strategy and manager', function () {
    $program = Activity::withoutRecording(fn (): Program => Program::factory()->create(['name' => 'Hope Center']));
    $strategyId = $program->strategy_id;
    $managerId = $program->manager_id;
    DB::table('programs')->where('id', $program->id)->update(['name' => 'Hope Centre']);

    Program::syncFromHr();

    expect($program->refresh())
        ->name->toBe('Hope Centre')
        ->strategy_id->toBe($strategyId)
        ->manager_id->toBe($managerId);
})->skip('Obsolete since one database (A2): Program::syncFromHr and the SyncProgramsFromHr middleware are gone; programs are Core rows loaded by hub:import-hr.');

test('a program removed from hr keeps the delivery under it', function () {
    $program = Program::factory()->create();
    placeRow(['program_id' => $program->id]);
    DB::table('programs')->where('id', $program->id)->delete();

    Program::syncFromHr();

    expect(Program::query()->find($program->id))->not->toBeNull()
        ->and(ProposalLocation::query()->where('program_id', $program->id)->count())->toBe(1);
})->skip('Obsolete since one database (A2): Program::syncFromHr and the SyncProgramsFromHr middleware are gone; programs are Core rows loaded by hub:import-hr.');

test('syncing never writes to hr', function () {
    insertHrProgram('Study Zone');
    $before = DB::table('programs')->get()->toArray();

    Program::syncFromHr();

    expect(DB::table('programs')->get()->toArray())->toEqual($before);
})->skip('Obsolete since one database (A2): Program::syncFromHr and the SyncProgramsFromHr middleware are gone; programs are Core rows loaded by hub:import-hr.');

test('a program can still reach HR’s copy of it, for the import and the drift report', function () {
    $hrId = insertHrProgram('Sha8er');
    $program = Program::factory()->create(['id' => $hrId, 'name_en' => 'Sha8er']);

    expect($program->hrProgram)->toBeInstanceOf(HrProgram::class)
        ->and($program->hrProgram->name)->toBe('Sha8er');
})->skip('Obsolete since one database (A2): Program::syncFromHr and the SyncProgramsFromHr middleware are gone; programs are Core rows loaded by hub:import-hr.');

test('an unassigned program has no strategy or manager', function () {
    $program = Program::factory()->unassigned()->create();

    expect($program->strategy)->toBeNull()
        ->and($program->manager)->toBeNull();
});

test('the sync middleware runs at most once a minute', function () {
    Cache::forget(SyncProgramsFromHr::CacheKey);
    $department = insertHrDepartment();
    $first = insertHrEmployee();
    $second = insertHrEmployee(firstNameEn: 'Lina');
    $program = Program::factory()->unassigned()->create();
    $position = insertHrPosition($department, 'Program Manager', $program->id);
    insertHrContract($first, $position);

    $middleware = new SyncProgramsFromHr;
    $next = fn (): Response => new Response;

    $middleware->handle(Request::create('/'), $next);

    expect($program->refresh()->manager_id)->toBe($first);

    DB::connection('hr')->table('contracts')->where('position_id', $position)->update(['employee_id' => $second]);
    $middleware->handle(Request::create('/'), $next);

    expect($program->refresh()->manager_id)->toBe($first);

    $this->travel(61)->seconds();
    $middleware->handle(Request::create('/'), $next);

    expect(Program::query()->count())->toBe(2);
})->skip('Obsolete since one database (A2): Program::syncFromHr and the SyncProgramsFromHr middleware are gone; programs are Core rows loaded by hub:import-hr.');

test('an unreachable hr database does not break the request and retries next time', function () {
    Cache::forget(SyncProgramsFromHr::CacheKey);
    config(['database.connections.hr.database' => '/missing/dir/hr.sqlite']);
    DB::purge('hr');

    $response = (new SyncProgramsFromHr)->handle(Request::create('/'), fn (): Response => new Response('ok'));

    expect($response->getContent())->toBe('ok')
        ->and(Cache::has(SyncProgramsFromHr::CacheKey))->toBeFalse();
})->skip('Obsolete since one database (A2): Program::syncFromHr and the SyncProgramsFromHr middleware are gone; programs are Core rows loaded by hub:import-hr.');
