<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support;

use App\Models\Activity;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Core\Models\User;
use Modules\MediaRequests\Enums\MediaRequestStatus as Status;
use Modules\MediaRequests\Models\MediaRequest;

/**
 * The numbers on the statistics page: the team, the requests and how
 * deliveries went, over the last N days (null for all time). Everything is
 * counted with grouped queries; no request is loaded as a model.
 *
 *   on time   delivered on the needed-by day
 *   early     delivered before it
 *   late      delivered after it
 *   unknown   imported from the old sheet, which has no delivery dates
 *   returned  sent back for changes (by the media manager or the requester)
 */
final class MediaRequestStats
{
    public const array Periods = [30, 90, 365, 0];

    /** Statuses where someone on the team holds the work. */
    private const array Held = [
        Status::Assigned, Status::InProgress, Status::InternalReview, Status::RequesterReview,
        Status::Production, Status::Delivery, Status::NeedsInfo,
    ];

    /** Delivered requests grouped by when they came in against the needed-by day. */
    private const string TimingColumns = <<<'SQL'
        COUNT(*) AS delivered,
        SUM(imported_from IS NOT NULL) AS unknown,
        SUM(imported_from IS NULL AND needed_by IS NOT NULL AND DATE(delivered_at) < needed_by) AS early,
        SUM(imported_from IS NULL AND needed_by IS NOT NULL AND DATE(delivered_at) > needed_by) AS late
        SQL;

    public function __construct(private readonly MediaTeam $team, private readonly WorkingHours $hours) {}

    /**
     * @return array{
     *     team: array{members: int, working: int, holding: int},
     *     requests: array{created: int, open: int, toClaim: int, waitingApproval: int, delivered: int, rejected: int, cancelled: int},
     *     byService: list<array{key: string, count: int}>,
     *     byType: list<array{key: string, service: string, type: string, count: int}>,
     *     bySpecialty: list<array{key: string, count: int}>,
     *     timing: array{early: int, onTime: int, late: int, unknown: int},
     *     returned: int,
     *     avgDays: float|null,
     *     people: list<array{user: User, skills: list<string>, delivered: int, timed: int, onTime: int, early: int, working: int, holding: int, returned: int}>,
     * }
     */
    public function for(?int $days): array
    {
        $since = $days !== null && $days > 0 ? now()->subDays($days)->startOfDay() : null;
        $members = $this->team->members();

        $byType = $this->createdByType($since);
        $byStatus = $this->createdByStatus($since);
        $open = $this->openByAssignee();
        $timing = $this->timing($since);
        $returned = $this->returnedIds($since);
        $returnedBy = $returned === [] ? [] : MediaRequest::query()
            ->whereIn('id', $returned)
            ->selectRaw('assignee_id, COUNT(*) AS n')
            ->groupBy('assignee_id')
            ->pluck('n', 'assignee_id')
            ->all();
        $delivered = $this->deliveredByAssignee($since);

        $people = $members->map(function ($user) use ($open, $delivered, $returnedBy): array {
            $employee = $user->employee_id;
            $mine = $open[$employee] ?? [];
            $done = $delivered[$employee] ?? ['delivered' => 0, 'unknown' => 0, 'early' => 0, 'late' => 0];
            $timed = $done['delivered'] - $done['unknown'];

            return [
                'user' => $user,
                'skills' => $this->team->skillsOf($user),
                'delivered' => $done['delivered'],
                'timed' => $timed,
                'onTime' => $timed - $done['late'],
                'early' => $done['early'],
                'working' => $mine[Status::InProgress->value] ?? 0,
                'holding' => array_sum(array_intersect_key($mine, array_flip(Status::values(self::Held)))),
                'returned' => (int) ($returnedBy[$employee] ?? 0),
            ];
        });

        $openTotals = $this->openTotals();

        return [
            'team' => [
                'members' => $members->count(),
                'working' => $people->filter(fn (array $p): bool => $p['working'] > 0)->count(),
                'holding' => $people->filter(fn (array $p): bool => $p['holding'] > 0)->count(),
            ],
            'requests' => [
                'created' => array_sum(array_column($byType, 'count')),
                'open' => array_sum($openTotals),
                'toClaim' => $openTotals[Status::ToClaim->value] ?? 0,
                'waitingApproval' => ($openTotals[Status::ProgramApproval->value] ?? 0) + ($openTotals[Status::MediaApproval->value] ?? 0),
                'delivered' => $timing['delivered'],
                'rejected' => $byStatus[Status::Rejected->value] ?? 0,
                'cancelled' => $byStatus[Status::Cancelled->value] ?? 0,
            ],
            'byService' => $this->grouped($byType, 'service'),
            'byType' => $byType,
            'bySpecialty' => $this->bySpecialty($byType),
            'timing' => [
                'early' => $timing['early'],
                'onTime' => $timing['delivered'] - $timing['unknown'] - $timing['early'] - $timing['late'],
                'late' => $timing['late'],
                'unknown' => $timing['unknown'],
            ],
            'returned' => count($returned),
            'avgDays' => $this->averageWorkDays($since),
            'people' => array_values($people->sortByDesc('delivered')->all()),
        ];
    }

    /**
     * Requests received in the period by service and type, largest first.
     *
     * @return list<array{key: string, service: string, type: string, count: int}>
     */
    private function createdByType(?CarbonInterface $since): array
    {
        $rows = MediaRequest::query()
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since))
            ->selectRaw('service, type, COUNT(*) AS n')
            ->groupBy('service', 'type')
            ->orderByDesc('n')
            ->get()
            ->map(fn (MediaRequest $row): array => [
                'key' => $row->service.'.'.$row->type,
                'service' => $row->service,
                'type' => $row->type,
                'count' => (int) $row->getAttribute('n'),
            ])
            ->all();

        return array_values($rows);
    }

    /**
     * @return array<string, int> status value => requests received in the period
     */
    private function createdByStatus(?CarbonInterface $since): array
    {
        return MediaRequest::query()
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since))
            ->whereIn('status', [Status::Rejected->value, Status::Cancelled->value])
            ->selectRaw('status, COUNT(*) AS n')
            ->groupBy('status')
            ->get()
            ->mapWithKeys(fn (MediaRequest $row): array => [$row->status->value => (int) $row->getAttribute('n')])
            ->all();
    }

    /**
     * @return array<string, int> status value => open requests
     */
    private function openTotals(): array
    {
        return MediaRequest::query()
            ->whereIn('status', Status::values(Status::open()))
            ->selectRaw('status, COUNT(*) AS n')
            ->groupBy('status')
            ->get()
            ->mapWithKeys(fn (MediaRequest $row): array => [$row->status->value => (int) $row->getAttribute('n')])
            ->all();
    }

    /**
     * @return array<int, array<string, int>> employee id => status value => open requests
     */
    private function openByAssignee(): array
    {
        $rows = MediaRequest::query()
            ->whereIn('status', Status::values(self::Held))
            ->whereNotNull('assignee_id')
            ->selectRaw('assignee_id, status, COUNT(*) AS n')
            ->groupBy('assignee_id', 'status')
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row->assignee_id][$row->status->value] = (int) $row->getAttribute('n');
        }

        return $result;
    }

    /**
     * Delivered in the period: the total and how they met the needed-by day.
     *
     * @return array{delivered: int, unknown: int, early: int, late: int}
     */
    private function timing(?CarbonInterface $since): array
    {
        $row = $this->deliveredQuery($since)->selectRaw(self::TimingColumns)->first();

        return [
            'delivered' => (int) ($row?->getAttribute('delivered') ?? 0),
            'unknown' => (int) ($row?->getAttribute('unknown') ?? 0),
            'early' => (int) ($row?->getAttribute('early') ?? 0),
            'late' => (int) ($row?->getAttribute('late') ?? 0),
        ];
    }

    /**
     * @return array<int, array{delivered: int, unknown: int, early: int, late: int}> employee id => timing
     */
    private function deliveredByAssignee(?CarbonInterface $since): array
    {
        return $this->deliveredQuery($since)
            ->whereNotNull('assignee_id')
            ->selectRaw('assignee_id, '.self::TimingColumns)
            ->groupBy('assignee_id')
            ->get()
            ->mapWithKeys(fn (MediaRequest $row): array => [(int) $row->assignee_id => [
                'delivered' => (int) $row->getAttribute('delivered'),
                'unknown' => (int) $row->getAttribute('unknown'),
                'early' => (int) $row->getAttribute('early'),
                'late' => (int) $row->getAttribute('late'),
            ]])
            ->all();
    }

    /**
     * @return Builder<MediaRequest>
     */
    private function deliveredQuery(?CarbonInterface $since): Builder
    {
        return MediaRequest::query()
            ->where('status', Status::Delivered->value)
            ->whereNotNull('delivered_at')
            ->when($since, fn ($query) => $query->where('delivered_at', '>=', $since));
    }

    /**
     * Ids of requests sent back for changes in the period.
     *
     * @return list<int>
     */
    private function returnedIds(?CarbonInterface $since): array
    {
        return array_values(Activity::query()
            ->where('module', 'media-requests')
            ->where('subject_type', (new MediaRequest)->getMorphClass())
            ->whereIn('event', ['media_request.changes_requested', 'media_request.returned_to_designer'])
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since))
            ->distinct()
            ->pluck('subject_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * Average working days from filing to delivery, none counted as less than
     * one; requests imported from the old sheet have no delivery date.
     */
    private function averageWorkDays(?CarbonInterface $since): ?float
    {
        $pairs = $this->deliveredQuery($since)->whereNull('imported_from')->get(['created_at', 'delivered_at']);

        if ($pairs->isEmpty()) {
            return null;
        }

        $days = $pairs->map(function (MediaRequest $request): int {
            $count = 0;
            $end = $request->delivered_at->toImmutable()->startOfDay();

            for ($day = $request->created_at->toImmutable()->startOfDay(); $day->lt($end); $day = $day->addDay()) {
                $count += $this->hours->isWorkDay($day) ? 1 : 0;
            }

            return max(1, $count);
        });

        return round($days->avg(), 1);
    }

    /**
     * @param  list<array{key: string, service: string, type: string, count: int}>  $rows
     * @return list<array{key: string, count: int}>
     */
    private function grouped(array $rows, string $by): array
    {
        return $this->ranked(collect($rows)->groupBy($by)->map(fn (Collection $group): int => (int) $group->sum('count'))->all());
    }

    /**
     * @param  list<array{key: string, service: string, type: string, count: int}>  $rows
     * @return list<array{key: string, count: int}>
     */
    private function bySpecialty(array $rows): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $key = $this->team->specialty($row['service'], $row['type']) ?? 'other';
            $counts[$key] = ($counts[$key] ?? 0) + $row['count'];
        }

        return $this->ranked($counts);
    }

    /**
     * @param  array<string, int>  $counts
     * @return list<array{key: string, count: int}>
     */
    private function ranked(array $counts): array
    {
        arsort($counts);

        return array_map(fn (string $key, int $count): array => ['key' => $key, 'count' => $count], array_keys($counts), $counts);
    }
}
