<?php

declare(strict_types=1);

namespace Modules\Hr\Support\News;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\User;
use Modules\Hr\Enums\News\AudienceType;
use Modules\Hr\Enums\News\NewsStatus;
use Modules\Hr\Models\News;
use Modules\Hr\Support\Desk\HrViewer;
use Modules\Hr\Support\News\Notifications\NewsDecisionNotice;
use Modules\Hr\Support\News\Notifications\NewsNotice;
use Throwable;

/**
 * News review (hc-hr HR-040, ported 2026-12-11): a manager publishes to their
 * own team; anything wider waits for HR. SaveNews and ChangeNewsState ask
 * needsApproval() whether an item goes out or waits; this class tells HR,
 * and approves or rejects. The HR of the author's governorate is told, or
 * the organisation-wide HR when that governorate has none.
 */
class NewsApproval
{
    /**
     * Who publishes without asking anyone: the people who manage every item
     * (HR, the general manager, administrators).
     */
    public static function publishesDirectly(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        $viewer = HrViewer::for($user);

        return $user->isAdministrator() || $viewer->isHr() || $viewer->seesOrganisation();
    }

    /**
     * A manager's team as employee ids: the people whose position reports to
     * one of the manager's positions, and the manager themself.
     *
     * @return list<int>
     */
    public static function teamEmployeeIds(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $viewer = HrViewer::for($user);
        $ids = $viewer->reportIds();

        if ($viewer->employeeId() !== null) {
            $ids[] = (int) $viewer->employeeId();
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * Would publishing to this audience wait for HR? Never for the people who
     * publish directly; for anyone else, unless the audience is a list of
     * people who are all in the author's team.
     *
     * @param  array<int|string>  $ids
     */
    public static function needsApproval(?User $user, AudienceType $audience, array $ids): bool
    {
        if (self::publishesDirectly($user)) {
            return false;
        }

        if ($audience !== AudienceType::Employees) {
            return true;
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        return $ids === [] || array_diff($ids, self::teamEmployeeIds($user)) !== [];
    }

    /**
     * May $user approve or reject $news? Administrators, organisation-wide
     * HR, and the HR of the author's governorate; only while it is pending.
     */
    public static function canApprove(?User $user, News $news): bool
    {
        if ($user === null || $news->status !== NewsStatus::Pending) {
            return false;
        }

        if ($user->isAdministrator()) {
            return true;
        }

        return self::coversAuthor($user, $news);
    }

    /** A manager's item is waiting: ask HR to review it. */
    public function requested(News $news): void
    {
        $this->send($this->hrUsers($news), new NewsNotice($news, 'requested'));
    }

    /** A manager published to their team: tell HR, for information. */
    public function publishedToTeam(News $news): void
    {
        $this->send($this->hrUsers($news), new NewsNotice($news, 'published_to_team'));
    }

    /** Publish a pending item, now or at the moment the author scheduled. */
    public function approve(User $reviewer, News $news): News
    {
        $news = DB::transaction(function () use ($reviewer, $news): News {
            $news = News::query()->lockForUpdate()->findOrFail($news->getKey());
            $this->authorize($reviewer, $news);

            $news->forceFill([
                'status' => NewsStatus::Published,
                'published_at' => $news->published_at?->isFuture() ? $news->published_at : now(),
                'archived_at' => null,
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
                'review_note' => null,
                'updated_by' => $reviewer->getKey(),
            ])->save();

            return $news;
        });

        $this->send(collect([$news->creator])->filter(), new NewsDecisionNotice($news, 'approved'));

        return $news;
    }

    /** Turn a pending item down; the author is told why and may edit and resend it. */
    public function reject(User $reviewer, News $news, string $reason): News
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reviewNote' => __('hr_news.review.reason_required')]);
        }

        $news = DB::transaction(function () use ($reviewer, $news, $reason): News {
            $news = News::query()->lockForUpdate()->findOrFail($news->getKey());
            $this->authorize($reviewer, $news);

            $news->forceFill([
                'status' => NewsStatus::Rejected,
                'reviewed_by' => $reviewer->getKey(),
                'reviewed_at' => now(),
                'review_note' => mb_substr($reason, 0, 2000),
                'updated_by' => $reviewer->getKey(),
            ])->save();

            return $news;
        });

        $this->send(collect([$news->creator])->filter(), new NewsDecisionNotice($news, 'rejected'));

        return $news;
    }

    /**
     * The HR of the author's governorate, else the organisation-wide HR;
     * never the author.
     *
     * @return Collection<int, User>
     */
    public function hrUsers(News $news): Collection
    {
        $hr = User::query()
            ->whereHas('roles', fn (Builder $query): Builder => $query->where('name', 'like', 'HR-%'))
            ->get()
            ->reject(fn (User $user): bool => $user->hasLostAccess() || (int) $user->getKey() === (int) $news->created_by);

        $local = $hr->filter(fn (User $user): bool => self::coversAuthor($user, $news, localOnly: true));

        return ($local->isNotEmpty() ? $local : $hr->filter(fn (User $user): bool => HrViewer::for($user)->cityScope() === null))->values();
    }

    /**
     * Whether $user is HR over the author's governorate. Organisation-wide HR
     * covers every one, unless only the governorate's own HR is asked for.
     */
    private static function coversAuthor(User $user, News $news, bool $localOnly = false): bool
    {
        $viewer = HrViewer::for($user);

        if (! $viewer->isHr()) {
            return ! $localOnly && $viewer->seesOrganisation();
        }

        $scope = $viewer->cityScope();

        if ($scope === null) {
            return ! $localOnly;
        }

        $authorCity = $news->creator === null ? null : HrViewer::for($news->creator)->cityId();

        return $authorCity !== null && in_array($authorCity, $scope, true);
    }

    private function authorize(User $reviewer, News $news): void
    {
        if (! self::canApprove($reviewer, $news)) {
            throw new AuthorizationException(__('hr_news.review.not_pending'));
        }
    }

    /**
     * A failed notice never undoes the publish or the review behind it.
     *
     * @param  Collection<int, User>  $users
     */
    private function send(Collection $users, NewsNotice $notice): void
    {
        foreach ($users as $user) {
            try {
                $user->notify($notice);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
