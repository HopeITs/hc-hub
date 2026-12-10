<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Employees;

use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPayload;
use App\Notifications\RecipientFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Throwable;

/**
 * Tells HR what an employee changed on their own profile: the employee edits
 * directly, with no approval, and HR of the employee's city reads a one-line
 * description of the change (field: before → after).
 *
 * Only an employee's own edits are reported; HR editing a record is the
 * ordinary audited path and notifies nobody. One save is one notification,
 * however many fields it changed.
 *
 * Values travel only for the fields in VALUE_SHOWN. Every other field (phones,
 * addresses, e-mail, marital status, children: the ones the activity log also
 * records by name only) is reported as "changed", so a notification never
 * carries more than the log does.
 */
final class ProfileEditNotifier
{
    /** The notice module HR already hears people news through (an open module: the sender names the recipients). */
    public const string MODULE = 'leaves';

    /** Fields whose before and after values may appear in the notification. */
    public const array VALUE_SHOWN = ['skills', 'interests'];

    /** The permission behind EmployeePolicy::update: who maintains the record. */
    private const string HR_PERMISSION = 'employees.update';

    public function __construct(private readonly RecipientFilter $filter) {}

    /**
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes  column => [before, after]
     */
    public function fieldsChanged(?User $actor, Employee $employee, array $changes): void
    {
        if ($changes === [] || ! $this->isOwnEdit($actor, $employee)) {
            return;
        }

        $lines = [];

        foreach ($changes as $column => [$before, $after]) {
            $lines[] = $this->localized(fn (string $locale): string => in_array($column, self::VALUE_SHOWN, true)
                ? __('hr_employees.notify.value_line', [
                    'field' => $this->fieldLabel($column, $locale),
                    'before' => $this->shown($before, $locale),
                    'after' => $this->shown($after, $locale),
                ], $locale)
                : __('hr_employees.notify.changed_line', ['field' => $this->fieldLabel($column, $locale)], $locale));
        }

        $this->send($actor, $employee, $lines);
    }

    /**
     * A new education, course, experience or family entry.
     *
     * @param  array<string, mixed>  $data
     */
    public function entryAdded(?User $actor, Employee $employee, string $kind, array $data = []): void
    {
        if (! $this->isOwnEdit($actor, $employee)) {
            return;
        }

        // The entry's own name, never a relative's phone.
        $summary = Str::limit(trim(match ($kind) {
            'education' => implode(' · ', array_filter([$data['name'] ?? null, $data['specialization'] ?? null])),
            'course' => (string) ($data['title'] ?? ''),
            'experience' => implode(' · ', array_filter([$data['job_title'] ?? null, $data['company'] ?? null])),
            'relative' => (string) ($data['name'] ?? ''),
            default => '',
        }), 80);

        $line = $this->localized(fn (string $locale): string => $summary === ''
            ? __('hr_employees.notify.added_line_bare', ['section' => __('hr_employees.notify.sections.'.$kind, [], $locale)], $locale)
            : __('hr_employees.notify.added_line', [
                'section' => __('hr_employees.notify.sections.'.$kind, [], $locale),
                'entry' => $summary,
            ], $locale));

        $this->send($actor, $employee, [$line]);
    }

    /**
     * HR accounts of the employee's city whose HR role may update the record
     * (EmployeePolicy::update's permission, on a role that covers the city).
     * National HR only when the city has none, so a change is never reported
     * to nobody. The editor is never told about their own change.
     *
     * @return Collection<int, User>
     */
    public function recipients(Employee $employee, ?User $except = null): Collection
    {
        $slug = strtoupper(trim((string) $employee->city?->slug));
        $users = $slug === '' ? collect() : $this->hrWithRoles($this->rolesCovering($slug));

        if ($users->isEmpty()) {
            $users = $this->hrWithRoles(['HR-'.City::NATIONAL_SLUG]);
        }

        return $users->reject(fn (User $user): bool => $except !== null && $user->is($except))->values();
    }

    /**
     * @param  array<int, array{en: string, ar: string}>  $lines
     */
    private function send(?User $actor, Employee $employee, array $lines): void
    {
        $recipients = $this->recipients($employee, $actor);

        if ($recipients->isEmpty()) {
            return;
        }

        $ids = $this->filter->apply($recipients->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(), self::MODULE, $actor?->id);
        $recipients = $recipients->filter(fn (User $user): bool => in_array((int) $user->id, $ids, true))->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $payload = new NotificationPayload(
            kind: NotificationKind::Action,
            module: self::MODULE,
            priority: NotificationPriority::Info,
            key: 'hr_employees.notify.profile_updated',
            params: [
                'employee' => ['localized' => ['en' => $employee->nameForLocale('en'), 'ar' => $employee->nameForLocale('ar')]],
                'changes' => ['localized' => [
                    'en' => implode('; ', array_column($lines, 'en')),
                    'ar' => implode('؛ ', array_column($lines, 'ar')),
                ]],
            ],
            subjectType: null,
            subjectId: null,
            actorId: $actor?->id,
            link: ['route' => 'hr.employees.show', 'parameters' => ['employee' => $employee->username]],
        );

        // Nothing is reported for a write that is rolled back.
        DB::afterCommit(function () use ($recipients, $payload): void {
            foreach ($recipients as $recipient) {
                try {
                    $recipient->notify(new AppNotification($payload));
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }

    private function isOwnEdit(?User $actor, Employee $employee): bool
    {
        return $actor !== null && $actor->employee_id !== null && (int) $actor->employee_id === (int) $employee->getKey();
    }

    /**
     * HR roles that cover a city: the regional ones listed in
     * access-control.hr_role_cities, else the city's own HR-<slug> role.
     *
     * @return list<string>
     */
    private function rolesCovering(string $slug): array
    {
        $roles = collect((array) config('access-control.hr_role_cities', []))
            ->filter(fn (mixed $slugs): bool => is_array($slugs) && in_array($slug, $slugs, true))
            ->keys()
            ->map(fn (mixed $name): string => (string) $name)
            ->all();
        $roles = array_values($roles);

        return $roles === [] ? ['HR-'.$slug] : $roles;
    }

    /**
     * @param  list<string>  $roles
     * @return Collection<int, User>
     */
    private function hrWithRoles(array $roles): Collection
    {
        return User::query()
            ->whereHas('roles', fn (Builder $query): Builder => $query
                ->whereIn('name', $roles)
                ->whereHas('permissions', fn (Builder $permission): Builder => $permission->where('name', self::HR_PERMISSION)))
            ->whereHas('employee', fn (Builder $query): Builder => $query->where('is_active', true))
            ->get(['id', 'employee_id', 'locale']);
    }

    private function fieldLabel(string $column, string $locale): string
    {
        return __('hr_employees.fields.'.$column, [], $locale);
    }

    private function shown(mixed $value, string $locale): string
    {
        $value = trim((string) $value);

        return $value === '' ? __('hr_employees.notify.empty', [], $locale) : Str::limit($value, 80);
    }

    /**
     * @return array{en: string, ar: string}
     */
    private function localized(callable $line): array
    {
        return ['en' => $line('en'), 'ar' => $line('ar')];
    }
}
