<?php

use Database\Factories\EmployeeFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaAssistantLesson;
use Modules\MediaRequests\Models\MediaAssistantLog;
use Modules\MediaRequests\Models\MediaPackFile;
use Modules\MediaRequests\Models\MediaProofread;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Models\MediaRequestComment;

/*
| The Media Requests schema (M03): six tables pointing at the hub's
| employees, programs and cities, one native status enum and factories.
*/

test('only the six media tables exist', function () {
    $tables = collect(DB::select('select table_name as name from information_schema.tables where table_schema = ? and table_name like ?', [DB::getDatabaseName(), 'media\_%']))
        ->pluck('name')
        ->reject(fn (string $table) => $table === 'media');

    expect($tables->sort()->values()->all())->toBe([
        'media_assistant_lessons', 'media_assistant_logs', 'media_pack_files',
        'media_proofreads', 'media_request_comments', 'media_requests',
    ]);
});

test('every factory creates a valid row', function () {
    foreach ([
        MediaRequest::factory(), MediaRequestComment::factory(), MediaAssistantLesson::factory(),
        MediaAssistantLog::factory(), MediaProofread::factory(), MediaPackFile::factory(),
    ] as $factory) {
        expect($factory->create()->exists)->toBeTrue();
    }
});

test('the request factory states land in the right status group', function () {
    expect(MediaRequest::factory()->create()->status)->toBe(MediaRequestStatus::ProgramApproval)
        ->and(MediaRequest::factory()->awaitingApproval()->create()->status)->toBe(MediaRequestStatus::MediaApproval)
        ->and(MediaRequest::factory()->inProgress()->create()->assignee_id)->not->toBeNull()
        ->and(MediaRequest::factory()->needsInfo()->create()->return_to)->toBe(MediaRequestStatus::MediaApproval)
        ->and(MediaRequest::factory()->delivered()->create()->status->isClosed())->toBeTrue()
        ->and(MediaRequest::factory()->rejected()->create()->status)->toBe(MediaRequestStatus::Rejected);
});

test('the status cast returns the enum and the stored value stays the old string', function () {
    $request = MediaRequest::factory()->create(['status' => MediaRequestStatus::InternalReview]);

    expect($request->fresh()->status)->toBe(MediaRequestStatus::InternalReview)
        ->and(DB::table('media_requests')->find($request->id)->status)->toBe('int_review');
});

test('the status enum keeps the old 16 values and groups them', function () {
    expect(array_map(fn ($c) => $c->value, MediaRequestStatus::cases()))->toBe([
        'pm_approval', 'mm_approval', 'to_claim', 'assigned', 'in_progress', 'int_review', 'req_review',
        'production', 'delivery', 'text_review', 'publishing', 'needs_info', 'on_hold',
        'delivered', 'rejected', 'cancelled',
    ])
        ->and(count(MediaRequestStatus::open()) + count(MediaRequestStatus::closed()))->toBe(16)
        ->and(MediaRequestStatus::TextReview->owner())->toBe('pr')
        ->and(MediaRequestStatus::Delivered->owner())->toBeNull();
});

test('every status has a label in both languages', function () {
    foreach (['en', 'ar'] as $locale) {
        app()->setLocale($locale);

        foreach (MediaRequestStatus::cases() as $status) {
            expect($status->label())->not->toStartWith('media_requests.');
        }
    }

    expect(MediaRequestStatus::Production->label('print'))->not->toBe(MediaRequestStatus::Production->label());
});

test('relations resolve to hub employees, programs and cities', function () {
    $program = Program::factory()->create();
    $city = City::factory()->create();
    $request = MediaRequest::factory()->inProgress()->create(['program_id' => $program->id, 'city_id' => $city->id]);
    $comment = MediaRequestComment::factory()->for($request)->create();
    $log = MediaAssistantLog::factory()->create(['media_request_id' => $request->id, 'program_id' => $program->id]);
    $lesson = MediaAssistantLesson::factory()->create(['city_id' => $city->id]);

    expect($request->requester->getKey())->toBe($request->requester_id)
        ->and($request->assignee->getKey())->toBe($request->assignee_id)
        ->and($request->program->is($program))->toBeTrue()
        ->and($request->city->is($city))->toBeTrue()
        ->and($request->comments->pluck('id')->all())->toBe([$comment->id])
        ->and($comment->author)->not->toBeNull()
        ->and($comment->mediaRequest->is($request))->toBeTrue()
        ->and($log->mediaRequest->is($request))->toBeTrue()
        ->and($request->assistantLogs->pluck('id')->all())->toBe([$log->id])
        ->and($lesson->city->is($city))->toBeTrue();
});

test('an employee who has a request cannot be deleted', function () {
    $request = MediaRequest::factory()->create();

    DB::table('employees')->where('id', $request->requester_id)->delete();
})->throws(QueryException::class);

test('deleting a program, a city or an assignee only clears the column', function () {
    $program = Program::factory()->create();
    $city = City::factory()->create();
    $request = MediaRequest::factory()->inProgress()->create(['program_id' => $program->id, 'city_id' => $city->id]);
    $assigneeId = $request->assignee_id;

    DB::table('programs')->where('id', $program->id)->delete();
    DB::table('cities')->where('id', $city->id)->delete();
    DB::table('employees')->where('id', $assigneeId)->delete();

    $row = DB::table('media_requests')->find($request->id);

    expect($row)->not->toBeNull()
        ->and($row->program_id)->toBeNull()
        ->and($row->city_id)->toBeNull()
        ->and($row->assignee_id)->toBeNull();
});

test('the text checker is a real foreign key that clears with the employee', function () {
    $checker = EmployeeFactory::new()->create();
    $request = MediaRequest::factory()->create(['text_ok_by' => $checker->id]);

    expect($request->textApprover->is($checker))->toBeTrue();

    DB::table('employees')->where('id', $checker->id)->delete();

    expect(DB::table('media_requests')->find($request->id)->text_ok_by)->toBeNull();
});

test('soft deleting a request keeps its comments and a forced delete removes them', function () {
    $request = MediaRequest::factory()->create();
    MediaRequestComment::factory()->for($request)->count(2)->create();

    $request->delete();

    expect(MediaRequest::count())->toBe(0)
        ->and(MediaRequest::withTrashed()->count())->toBe(1)
        ->and(MediaRequestComment::count())->toBe(2);

    $request->forceDelete();

    expect(MediaRequestComment::count())->toBe(0);
});

test('a request keeps its assistant log when it is forced out, with the link cleared', function () {
    $request = MediaRequest::factory()->create();
    $log = MediaAssistantLog::factory()->create(['media_request_id' => $request->id]);

    $request->forceDelete();

    expect($log->fresh()->media_request_id)->toBeNull();
});

test('the three list indexes and the unique reference exist', function () {
    $indexes = collect(Schema::getIndexes('media_requests'));
    $columns = $indexes->map(fn (array $index) => implode(',', $index['columns']))->all();

    expect($columns)->toContain('service,status', 'program_id,status', 'assignee_id,status', 'reference');

    MediaRequest::factory()->create(['reference' => 'MR-001-26-00001']);
    MediaRequest::factory()->create(['reference' => 'MR-001-26-00001']);
})->throws(QueryException::class);

test('a proofread belongs to its employee and a pack path is unique', function () {
    $proofread = MediaProofread::factory()->create(['result' => ['language' => 'ar']]);

    expect($proofread->fresh()->result)->toBe(['language' => 'ar'])
        ->and($proofread->employee->getKey())->toBe($proofread->employee_id);

    MediaPackFile::factory()->create(['path' => 'a/b.svg']);
    MediaPackFile::factory()->create(['path' => 'a/b.svg']);
})->throws(QueryException::class);
