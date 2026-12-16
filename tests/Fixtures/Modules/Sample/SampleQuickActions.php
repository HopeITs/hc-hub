<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Sample;

use App\Support\Modules\Contracts\QuickActionSource;
use Modules\Core\Models\User;

final class SampleQuickActions implements QuickActionSource
{
    public const string CreateAbility = 'sample.create';

    public function actions(): array
    {
        return [
            [
                'key' => 'sample-new',
                'route' => 'sample.index',
                'icon' => 'plus',
                'label' => 'New sample',
                'allows' => fn (User $user): bool => $user->can(self::CreateAbility),
            ],
            [
                'key' => 'sample-page',
                'route' => 'sample.index',
                'icon' => 'document-plus',
                'label' => 'New sample page',
                'allows' => fn (User $user): bool => $user->can(self::CreateAbility),
                'direct' => true,
            ],
            // Its own rule says yes to everyone; the donors page it opens still decides.
            [
                'key' => 'sample-donor',
                'route' => 'donors.index',
                'icon' => 'gift',
                'label' => 'New sample donor',
                'allows' => fn (User $user): bool => true,
            ],
        ];
    }
}
