<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HomeLayoutFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\User;

/**
 * One person's home screen under one role (App\Support\Home\HomeLayout::roleKey):
 * the tiles in display order, as home-screen.js sends them. Always read
 * through App\Support\Home\HomeLayout::clean(), never drawn as stored.
 *
 * @property int $id
 * @property int $user_id
 * @property string $role
 * @property list<array<string, mixed>>|null $layout
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['user_id', 'role', 'layout'])]
class HomeLayout extends Model
{
    /** @use HasFactory<HomeLayoutFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'layout' => 'array',
        ];
    }
}
