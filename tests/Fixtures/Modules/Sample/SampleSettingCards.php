<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Sample;

use App\Support\Modules\Contracts\SettingCardSource;
use Modules\Core\Models\User;

final class SampleSettingCards implements SettingCardSource
{
    public function heading(): string
    {
        return 'Sample module';
    }

    public function cards(): array
    {
        return [[
            'key' => 'sample-setting',
            'route' => 'sample.index',
            'parameters' => [],
            'title' => 'Sample setting',
            'lead' => 'What the sample module lets you set.',
            'icon' => 'nav-settings',
            'allows' => fn (User $user): bool => $user->can(SampleServiceProvider::Ability),
        ]];
    }
}
