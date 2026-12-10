<?php

namespace Database\Factories;

use App\Models\HomeLayout;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Core\Models\User;

/**
 * @extends Factory<HomeLayout>
 */
class HomeLayoutFactory extends Factory
{
    /**
     * A saved layout of one shown tile under the Team Member role.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'role' => 'Team Member',
            'layout' => [['key' => 'needs', 'size' => '6x4', 'pinned' => false, 'hidden' => false]],
        ];
    }
}
