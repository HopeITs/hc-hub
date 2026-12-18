<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Illuminate\Database\Eloquent\Collection;
use Modules\Core\Models\Center;
use Modules\Core\Models\User;
use Modules\Hr\Models\Department;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Enums\HolderType;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Models\Custody;

/**
 * An asset's custody history as the show page's custody tab prints it, in a
 * fixed number of queries however long it is: the custodies with their
 * employee's name columns, the people who handed over, confirmed and took
 * back in ONE query (the User name accessor would read the whole user
 * directory), and centers and departments through their remembered lookups.
 */
final class CustodyHistory
{
    /**
     * Every custody of $asset, newest first.
     *
     * @return array{custodies: Collection<int, Custody>, users: array<int, string>}
     */
    public static function of(Asset $asset): array
    {
        $custodies = $asset->custodies()
            ->with('employee:'.implode(',', Employee::NameColumns))
            ->orderByDesc('handed_at')
            ->orderByDesc('id')
            ->get();

        return ['custodies' => $custodies, 'users' => self::userNames($custodies)];
    }

    /**
     * Who held the asset under $custody. Needs `employee` loaded.
     */
    public static function holderName(Custody $custody): string
    {
        return match ($custody->holder_type) {
            HolderType::Employee => (string) $custody->employee?->name,
            HolderType::Center => Center::nameOf($custody->center_id),
            HolderType::Department => $custody->department_id === null ? '' : Department::nameOf($custody->department_id),
            HolderType::Store => HolderType::Store->label(),
        };
    }

    /**
     * The names of the users who handed over, confirmed or took back any of
     * $custodies, in the interface language: their employee's name, else
     * their email. One query.
     *
     * @param  Collection<int, Custody>  $custodies
     * @return array<int, string>
     */
    private static function userNames(Collection $custodies): array
    {
        $ids = $custodies
            ->flatMap(fn (Custody $custody): array => [$custody->handed_by, $custody->acknowledged_by, $custody->received_by])
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        $arabic = app()->getLocale() === 'ar';

        return User::query()
            ->toBase()
            ->leftJoin('employees', 'employees.id', '=', 'users.employee_id')
            ->whereIn('users.id', $ids)
            ->get(['users.id', 'users.email', 'employees.first_name_en', 'employees.last_name_en', 'employees.first_name_ar', 'employees.last_name_ar'])
            ->mapWithKeys(function (object $row) use ($arabic): array {
                $english = trim($row->first_name_en.' '.$row->last_name_en);
                $local = $arabic ? trim($row->first_name_ar.' '.$row->last_name_ar) : $english;

                return [(int) $row->id => $local !== '' ? $local : ($english !== '' ? $english : (string) $row->email)];
            })
            ->all();
    }
}
