<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Notifications;

use App\Enums\NotificationKind;
use App\Enums\NotificationPriority;
use App\Notifications\AppNotification;
use App\Notifications\EmployeeRecipients;
use App\Notifications\NotificationPayload;
use App\Notifications\RecipientFilter;
use Modules\Core\Models\User;
use Modules\MediaRequests\Events\MediaRequestStepTaken;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/**
 * Sends the media request notices through the hub's one notification class:
 * one for every workflow step (the sentence is the step's activity sentence,
 * notifications.events.media_request.{step}) and one per scheduled reminder
 * (due_soon, due_today, overdue, review_waiting). Who hears is decided by
 * MediaRequestAudience; RecipientFilter drops the actor and anyone who muted
 * the `media-requests` module, except the person addressed.
 */
final class MediaRequestNotices
{
    public const string Module = 'media-requests';

    public function __construct(
        private readonly MediaRequestAudience $audience,
        private readonly RecipientFilter $filter,
        private readonly EmployeeRecipients $employees,
        private readonly MediaTeam $team,
    ) {}

    /**
     * Tell the people a step concerns; returns how many were told.
     */
    public function step(MediaRequestStepTaken $event): int
    {
        $people = $this->audience->forStep($event->request, $event->step, $event->actorEmployeeId);
        $actor = $this->team->userOf($event->actorEmployeeId);
        $actorNames = $event->actorEmployeeId === null ? [] : ($this->employees->names([$event->actorEmployeeId])[$event->actorEmployeeId] ?? []);

        return $this->send(
            $event->request,
            $event->step,
            $people,
            NotificationPriority::Info,
            ['actor' => ['localized' => $actorNames]],
            $actor?->id,
        );
    }

    /**
     * Tell the people a reminder concerns; returns how many were told.
     *
     * @param  array<string, mixed>  $params
     */
    public function reminder(MediaRequest $request, string $kind, array $params = []): int
    {
        return $this->send(
            $request,
            $kind,
            ['direct' => $this->audience->forReminder($request, $kind), 'copies' => []],
            NotificationPriority::Important,
            $params,
            null,
        );
    }

    /**
     * Where a notice opens: the request's own page once it exists (M08),
     * the list until then.
     *
     * @return array{route: string, parameters: array<string, mixed>}
     */
    public function link(MediaRequest $request): array
    {
        return ['route' => 'media-requests.index', 'parameters' => []];
    }

    /**
     * @param  array{direct: list<User>, copies: list<User>}  $people
     * @param  array<string, mixed>  $params
     */
    private function send(MediaRequest $request, string $event, array $people, NotificationPriority $priority, array $params, ?int $actorId): int
    {
        $direct = array_map(fn (User $user): int => $user->id, $people['direct']);
        $everyone = [...$people['direct'], ...$people['copies']];
        $ids = $this->filter->apply(array_map(fn (User $user): int => $user->id, $everyone), self::Module, $actorId, $direct);

        $recipients = User::query()->whereKey($ids)->get();

        foreach ($recipients as $user) {
            $user->notify(new AppNotification(new NotificationPayload(
                kind: NotificationKind::Action,
                module: self::Module,
                priority: $priority,
                key: 'notifications.events.media_request.'.$event,
                params: ['subject' => $request->activityLabel(), ...$params],
                subjectType: $request->getMorphClass(),
                subjectId: (int) $request->getKey(),
                actorId: $actorId,
                link: $this->link($request),
            )));
        }

        return $recipients->count();
    }
}
