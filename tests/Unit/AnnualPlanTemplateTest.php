<?php

declare(strict_types=1);

/**
 * UI 4.3: the annual plan pages are built from the shared components. Their own
 * `ap-*` layout system is gone; the stylesheet keeps only the drawings the shared
 * components do not make (the plan timeline and the live plan week strip).
 */
function annualPlanScreenViews(): array
{
    $views = glob(dirname(__DIR__, 2).'/modules/Tracking/resources/views/pages/annual-plans/*.blade.php') ?: [];

    return array_values(array_filter($views, fn (string $path): bool => ! str_ends_with($path, '-print.blade.php')));
}

it('builds the annual plan pages without the old page-level classes', function (): void {
    $drawings = ['ap-tl', 'ap-m', 'ap-b', 'ap-o', 'ap-gantt', 'ap-gr', 'ap-legend', 'ap-lg', 'ap-bar', 'ap-weeks', 'ap-wrow', 'ap-wline', 'ap-mlab'];
    $offenders = [];

    foreach (annualPlanScreenViews() as $path) {
        $source = file_get_contents($path);

        preg_match_all('/(?<![\w-])(ap-[a-z][\w-]*|dk-(?:btn|pill|chip|chips|num|primary|ghost)\b)/', $source, $found);

        foreach (array_diff(array_unique($found[1]), $drawings) as $class) {
            $offenders[] = basename($path).': '.$class;
        }

        if (str_contains($source, '<style') || preg_match('/@php\s*\(/', $source) === 1) {
            $offenders[] = basename($path).': per-page style or @php() shorthand';
        }
    }

    expect(annualPlanScreenViews())->not->toBeEmpty()
        ->and($offenders)->toBe([]);
});

it('keeps only the plan drawings in the annual plan stylesheet', function (): void {
    $css = file_get_contents(dirname(__DIR__, 2).'/resources/css/annual-plan.css');
    $rules = preg_replace('#/\*.*?\*/#s', '', $css);

    preg_match_all('/\.(ap-[a-z][\w-]*)/', $rules, $found);

    expect(array_values(array_unique($found[1])))->toEqualCanonicalizing(['ap-tl', 'ap-m', 'ap-b', 'ap-o', 'ap-gantt', 'ap-gr', 'ap-legend', 'ap-lg', 'ap-bar', 'ap-weeks', 'ap-wrow', 'ap-wline', 'ap-mlab'])
        ->and($rules)->not->toMatch('/#[0-9a-fA-F]{3,8}\b/')
        ->and(trim(preg_replace('/@layer components \{.*\}/s', '', $rules)))->toBe('');
});
