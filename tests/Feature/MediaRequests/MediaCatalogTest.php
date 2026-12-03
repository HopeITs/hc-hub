<?php

use Illuminate\Support\Carbon;
use Modules\MediaRequests\Support\MediaCatalog;
use Modules\MediaRequests\Support\MediaLeadTime;

/*
| The request catalogue (M08): services and types, the follow-up questions
| that depend on earlier answers, cleaning and required answers, labels in
| both languages, and the lead-time and rush rules the form enforces.
*/

test('the catalogue offers four services to request, and HC_PACK only as a shortcut', function () {
    $catalog = app(MediaCatalog::class);

    expect($catalog->requestServices())->toBe(['001', '002', '003', '004'])
        ->and($catalog->types('001'))->toBe(['new', 'edit', 'print', 'production'])
        ->and($catalog->isValidType('002', 'shoot'))->toBeTrue()
        ->and($catalog->isValidType('002', 'post'))->toBeFalse()
        ->and($catalog->isValidType(null, 'new'))->toBeFalse();
});

test('follow-up questions appear only for the answers that need them', function () {
    $catalog = app(MediaCatalog::class);
    $keys = fn (array $answers): array => array_column($catalog->visibleFields('001', 'new', $answers, 'details'), 'key');

    expect($keys(['format' => 'social']))->toContain('socialKind')->not->toContain('posterSize')
        ->and($keys(['format' => 'poster', 'versions' => ['print']]))->toContain('posterSize')
        ->and($keys(['format' => 'poster', 'versions' => ['square']]))->not->toContain('posterSize')
        ->and($keys(['format' => 'social', 'socialKind' => ['carousel']]))->toContain('slides');
});

test('optional questions belong to the last step only', function () {
    $catalog = app(MediaCatalog::class);

    expect(array_column($catalog->visibleFields('001', 'new', ['format' => 'poster'], 'extra'), 'key'))->toContain('logos')
        ->and(array_column($catalog->visibleFields('001', 'new', ['format' => 'poster'], 'details'), 'key'))->not->toContain('logos');
});

test('clean keeps only visible, allowed and well-shaped answers', function () {
    $clean = app(MediaCatalog::class)->clean('001', 'new', [
        'format' => 'social',
        'socialKind' => ['post', 'hacked'],
        'posterSize' => 'A4',
        'slides' => '3',
        'unknown' => 'x',
    ]);

    expect($clean)->toBe(['format' => 'social', 'socialKind' => ['post']]);
});

test('missing lists the visible required questions without an answer', function () {
    $catalog = app(MediaCatalog::class);

    expect(array_keys($catalog->missing('001', 'new', [], 'details')))->toContain('format')
        ->and($catalog->missing('001', 'new', ['format' => 'social', 'socialKind' => ['post'], 'langs' => ['ar']], 'details'))->toBe([])
        ->and($catalog->missing('002', 'shoot', ['coverage' => 'event'], 'details'))->toHaveKeys(['eventDate', 'place', 'children']);
});

test('answers read back in the language of the page', function () {
    $catalog = app(MediaCatalog::class);
    $answers = ['format' => 'poster', 'versions' => ['print', 'square']];

    app()->setLocale('en');
    $english = collect($catalog->summary('001', 'new', $answers))->pluck('value', 'key');

    app()->setLocale('ar');
    $arabic = collect($catalog->summary('001', 'new', $answers))->pluck('value', 'key');

    expect($english['format'])->toBe('Poster')
        ->and($arabic['format'])->toBe('بوستر')
        ->and($arabic['format'])->not->toBe($english['format']);
});

test('a design takes four working days: sent on Friday afternoon it is ready on Thursday', function () {
    $friday = Carbon::parse('2026-12-04 16:30', 'Asia/Damascus');

    expect(app(MediaLeadTime::class)->earliest('001', 'new', [], $friday)->toDateString())->toBe('2026-12-10');
});

test('sent early on a working day, that day counts', function () {
    $monday = Carbon::parse('2026-12-07 09:00', 'Asia/Damascus');

    expect(app(MediaLeadTime::class)->earliest('001', 'edit', [], $monday)->toDateString())->toBe('2026-12-07')
        ->and(app(MediaLeadTime::class)->earliest('001', 'new', [], $monday)->toDateString())->toBe('2026-12-10');
});

test('printing outside adds market days, and a design that is also printed adds more', function () {
    $lead = app(MediaLeadTime::class);

    expect($lead->plan('001', 'print'))->toBe([1, 2])
        ->and($lead->needsOutside('001', 'print'))->toBeTrue()
        ->and($lead->plan('001', 'new', ['alsoPrint' => 'yes']))->toBe([4, 2])
        ->and($lead->needsOutside('001', 'new'))->toBeFalse();
});

test('a date earlier than the team can manage is a rush', function () {
    $this->travelTo(Carbon::parse('2026-12-07 09:00', 'Asia/Damascus'));
    $lead = app(MediaLeadTime::class);

    expect($lead->isRush('2026-12-08', '001', 'new'))->toBeTrue()
        ->and($lead->isRush('2026-12-10', '001', 'new'))->toBeFalse()
        ->and($lead->isRush('', '001', 'new'))->toBeFalse();
});

test('the needed-by date must be a working day', function () {
    $rule = app(MediaLeadTime::class)->workDayRule();
    $fails = function (string $date) use ($rule): bool {
        $failed = false;
        $rule('neededBy', $date, function () use (&$failed): void {
            $failed = true;
        });

        return $failed;
    };

    expect($fails('2026-12-05'))->toBeTrue()
        ->and($fails('2026-12-07'))->toBeFalse();
});

test('the request name must be English letters, digits, space, dash or underscore', function () {
    expect(preg_match(MediaCatalog::TITLE_PATTERN, 'Spring_Certificate 2'))->toBe(1)
        ->and(preg_match(MediaCatalog::TITLE_PATTERN, 'شهادة'))->toBe(0)
        ->and(preg_match(MediaCatalog::TITLE_PATTERN, '_x'))->toBe(0);
});
