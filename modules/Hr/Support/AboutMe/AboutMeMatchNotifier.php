<?php

declare(strict_types=1);

namespace Modules\Hr\Support\AboutMe;

use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Notifications\AppNotification;
use App\Notifications\NotificationPayload;
use App\Notifications\RecipientFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;
use Modules\Hr\Models\Employee;
use Modules\Hr\Models\Interest;
use Throwable;

/**
 * Tells the people who asked to know ("notify me about matches") that a
 * colleague shares an interest with them (ported from hc-hr's notifier of
 * the same name). Calm by design:
 *  - only when the colleague shares their space, and only for an interest
 *    they have just added, never for ones already there;
 *  - one notification per colleague per save, naming what they have in common;
 *  - at most one per recipient a day, whoever it is about.
 *
 * Filed under HR's people notices (ProfileEditNotifier::MODULE), so muting
 * them silences this too.
 */
final class AboutMeMatchNotifier
{
    public const string MODULE = 'leaves';

    /** Every match notice carries a group key starting with this, so a day's limit can find them. */
    public const string GROUP_PREFIX = 'about-me-match:';

    public function __construct(private readonly RecipientFilter $filter) {}

    /**
     * @param  Collection<int, Interest>  $added  interests the person did not have before this save
     * @return int notifications sent
     */
    public function added(Employee $person, Collection $added): int
    {
        if ($added->isEmpty() || ! $person->is_active || ! $person->about_shared) {
            return 0;
        }

        $addedIds = $added->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $sent = 0;

        $recipients = Employee::query()
            ->where('is_active', true)
            ->where('about_notify_matches', true)
            ->whereKeyNot($person->getKey())
            ->whereHas('interestTags', fn (Builder $query): Builder => $query->whereIn('interests.id', $addedIds))
            ->with(['account', 'interestTags' => fn (mixed $query): mixed => $query->whereIn('interests.id', $addedIds)])
            ->get();

        foreach ($recipients as $recipient) {
            $user = $recipient->account;

            if (! $user instanceof User || $this->alreadyToldToday($user) || $this->filter->apply([(int) $user->id], self::MODULE, null) === []) {
                continue;
            }

            $common = $recipient->interestTags;
            $payload = new NotificationPayload(
                kind: NotificationKind::Action,
                module: self::MODULE,
                priority: NotificationPriority::Info,
                key: 'hr_about_me.notify.line',
                params: [
                    'name' => ['localized' => ['en' => $person->nameForLocale('en'), 'ar' => $person->nameForLocale('ar')]],
                    'interests' => ['localized' => [
                        'en' => $common->map(fn (Interest $interest): string => $interest->labelFor('en'))->implode(', '),
                        'ar' => $common->map(fn (Interest $interest): string => $interest->labelFor('ar'))->implode('، '),
                    ]],
                ],
                subjectType: null,
                subjectId: null,
                groupKey: self::GROUP_PREFIX.$person->getKey(),
                link: ['route' => 'hr.employees.show', 'parameters' => ['employee' => $person->username]],
            );

            DB::afterCommit(function () use ($user, $payload): void {
                try {
                    $user->notify(new AppNotification($payload));
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
            $sent++;
        }

        return $sent;
    }

    private function alreadyToldToday(User $user): bool
    {
        return DB::table('notifications')
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->getKey())
            ->where('group_key', 'like', self::GROUP_PREFIX.'%')
            ->where('created_at', '>=', now()->subDay())
            ->exists();
    }
}
