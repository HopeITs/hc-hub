<?php

use Modules\Core\Models\City;
use Modules\Hr\Support\Recruitment\Text;

test('a city HR role shows the city name in the interface language', function () {
    City::factory()->create(['slug' => 'ALP', 'name_en' => 'Aleppo', 'name_ar' => 'حلب']);

    expect(Text::roleLabel('HR-ALP'))->toBe('HR · Aleppo');

    app()->setLocale('ar');
    City::forgetLookups();

    expect(Text::roleLabel('HR-ALP'))->toBe('HR · حلب');
});

test('an unknown city code and other roles are shown as stored', function () {
    expect(Text::roleLabel('HR-XYZ'))->toBe('HR · XYZ')
        ->and(Text::roleLabel('manager'))->toBe('manager')
        ->and(Text::roleLabel(null))->toBe('');
});
