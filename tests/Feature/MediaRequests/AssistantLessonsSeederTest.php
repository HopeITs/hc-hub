<?php

use App\Models\Activity;
use Database\Seeders\RealMediaAssistantLessonsSeeder;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\MediaAssistantLesson;

it('brings in the lessons taught in the old app, matched to hub programs and cities by slug', function (): void {
    $program = Program::query()->where('slug', 'HC')->first() ?? Program::factory()->create(['slug' => 'HC']);
    $city = City::query()->where('slug', 'SYR')->first() ?? City::factory()->create(['slug' => 'SYR']);
    $activitiesBefore = Activity::query()->count();

    $this->seed(RealMediaAssistantLessonsSeeder::class);

    expect(MediaAssistantLesson::query()->count())->toBe(5)
        ->and(Activity::query()->count())->toBe($activitiesBefore);

    $logo = MediaAssistantLesson::query()->where('phrase', 'بدي لوغو هوب سنتر')->sole();
    expect($logo->program_id)->toBe($program->id)
        ->and($logo->city_id)->toBe($city->id)
        ->and($logo->employee_id)->toBeNull();

    $card = MediaAssistantLesson::query()->where('phrase', 'بدي كرت')->sole();
    expect($card->keywords)->toBe(['Card'])
        ->and($card->only(['meaning', 'service', 'type', 'format']))
        ->toBe(['meaning' => 'request', 'service' => '001', 'type' => 'new', 'format' => 'invite']);
});

it('adds nothing when it runs a second time', function (): void {
    $this->seed(RealMediaAssistantLessonsSeeder::class);
    $this->seed(RealMediaAssistantLessonsSeeder::class);

    expect(MediaAssistantLesson::query()->count())->toBe(5);
});
