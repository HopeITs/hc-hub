<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;

/**
 * The staff a recruitment picker offers (interview panel, review access):
 * active employees only, each labelled "name · position · email" so two
 * people with the same name can be told apart.
 */
final class StaffPicker
{
    /**
     * @param  Builder<User>  $users  already narrowed by the caller (people taken, the applicant)
     * @return array<int, string> user id => label, by label
     */
    public static function options(Builder $users): array
    {
        $directory = User::directory();

        return $users
            ->whereHas('employee', fn (Builder $employee): Builder => $employee->where('is_active', true))
            ->with('employee.contracts.position.jobLevel')
            ->get(['id', 'employee_id'])
            ->mapWithKeys(fn (User $user): array => [(int) $user->getKey() => self::label(
                $directory[(int) $user->getKey()] ?? ['name' => '#'.$user->getKey(), 'email' => ''],
                $user->employee,
            )])
            ->sort()
            ->all();
    }

    /** @param  array{name: string, email: string}  $entry */
    private static function label(array $entry, ?Employee $employee): string
    {
        $position = trim((string) $employee?->primaryContract()?->position?->title);

        return collect([$entry['name'], $position, $entry['name'] !== $entry['email'] ? $entry['email'] : ''])
            ->filter(fn (string $part): bool => $part !== '')
            ->implode(' · ');
    }
}
