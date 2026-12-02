<?php

declare(strict_types=1);

namespace Modules\Hr\Actions\Employees;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Support\Employees\HrMedia;

/**
 * Add or change one row of an employee's record: an education, a past job
 * (experience), a course or a relative. Education, experience and course
 * rows may carry one supporting file.
 *
 * HR in scope may do all of it. An active employee may only add a new row to
 * their own record (mayAddOwn); changing or removing one stays with HR.
 */
class SaveEmployeeRecord
{
    /** kind => [relation, hr_media model type or null]. */
    public const KINDS = [
        'education' => ['educations', HrMedia::EDUCATION],
        'experience' => ['experiences', HrMedia::EXPERIENCE],
        'course' => ['courses', HrMedia::COURSE],
        'relative' => ['relatives', null],
    ];

    /** The kinds an employee may add to their own record. */
    public const OWN_KINDS = ['education', 'experience', 'course', 'relative'];

    /**
     * May $user add a new row of $kind to $employee's own record? Only the
     * active owner, and never a document.
     */
    public static function mayAddOwn(?User $user, Employee $employee, string $kind): bool
    {
        return $user !== null
            && $user->employee_id !== null
            && (int) $user->employee_id === (int) $employee->getKey()
            && (bool) $employee->is_active
            && in_array($kind, self::OWN_KINDS, true);
    }

    /**
     * @param  array<string, mixed>  $data  validated columns of the row
     */
    public function handle(Employee $employee, string $kind, ?int $id, array $data, ?UploadedFile $file = null): Model
    {
        if ($id !== null || ! self::mayAddOwn(auth()->user(), $employee, $kind)) {
            Gate::authorize('update', $employee);
        }

        [$relation, $mediaType] = self::KINDS[$kind] ?? throw new InvalidArgumentException("Unknown employee record kind [{$kind}].");

        $row = $id === null
            ? $employee->{$relation}()->create($data)
            : tap($employee->{$relation}()->findOrFail($id))->update($data);

        if ($file !== null && $mediaType !== null) {
            HrMedia::clear($mediaType, (int) $row->getKey(), 'file');
            HrMedia::store($file, $mediaType, (int) $row->getKey(), 'file');
        }

        return $row;
    }

    public function delete(Employee $employee, string $kind, int $id): void
    {
        Gate::authorize('update', $employee);

        [$relation, $mediaType] = self::KINDS[$kind] ?? throw new InvalidArgumentException("Unknown employee record kind [{$kind}].");

        $row = $employee->{$relation}()->findOrFail($id);

        if ($mediaType !== null) {
            HrMedia::clear($mediaType, (int) $row->getKey(), 'file');
        }

        $row->delete();
    }
}
