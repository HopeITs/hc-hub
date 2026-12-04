<?php

namespace Database\Seeders;

use App\Models\Activity;
use Illuminate\Database\Seeder;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\MediaAssistantLesson;

/**
 * What the media manager taught the request assistant in the old media app,
 * exported from its media_assistant_lessons table on 2026-12-04.
 *
 * Deliberately NOT wired into DatabaseSeeder::run() — this is real data, not
 * demo data every fresh dev/test database should get — and not part of
 * RealDataSeeder, which is programme and funding data. Run it explicitly:
 *
 *     php artisan db:seed --class=RealMediaAssistantLessonsSeeder
 *
 * Programs and cities are resolved by slug, never by the old app's ids. The
 * teacher is left empty: the old employee ids do not exist in the hub.
 * `updateOrCreate` on the phrase makes re-running it a no-op. Runs with
 * activity recording off, same as DatabaseSeeder — see
 * .ai/rules/database-seeders.md.
 */
class RealMediaAssistantLessonsSeeder extends Seeder
{
    public function run(): void
    {
        Activity::withoutRecording(function (): void {
            $programs = Program::query()->pluck('id', 'slug');
            $cities = City::query()->pluck('id', 'slug');

            foreach ($this->lessons() as $lesson) {
                MediaAssistantLesson::query()->updateOrCreate(
                    ['phrase' => $lesson['phrase']],
                    [
                        'keywords' => $lesson['keywords'] ?? null,
                        'meaning' => $lesson['meaning'],
                        'service' => $lesson['service'] ?? null,
                        'type' => $lesson['type'] ?? null,
                        'format' => $lesson['format'] ?? null,
                        'tool' => $lesson['tool'] ?? null,
                        'program_id' => isset($lesson['program']) ? $programs->get($lesson['program']) : null,
                        'city_id' => isset($lesson['city']) ? $cities->get($lesson['city']) : null,
                    ],
                );
            }
        });
    }

    /**
     * @return list<array{phrase: string, meaning: string, keywords?: list<string>, service?: string, type?: string, format?: string, tool?: string, program?: string, city?: string}>
     */
    protected function lessons(): array
    {
        return [
            ['phrase' => 'بدي لوغو هوب سنتر', 'meaning' => 'request', 'program' => 'HC', 'city' => 'SYR'],
            ['phrase' => 'بدي كرت', 'meaning' => 'request', 'keywords' => ['Card'], 'service' => '001', 'type' => 'new', 'format' => 'invite'],
            ['phrase' => 'عندي فواتير بدها تفريغ', 'meaning' => 'generator', 'tool' => 'text'],
            ['phrase' => 'طلب توظيف HR', 'meaning' => 'generator', 'tool' => 'poster', 'program' => 'HC'],
            ['phrase' => 'بدي أعمل ريل', 'meaning' => 'generator', 'tool' => 'reels'],
        ];
    }
}
