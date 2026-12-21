<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Desk;

use App\Support\Modules\Contracts\DeskPanelSource;
use Closure;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;
use Modules\Hr\Support\Desk\Cards\AttentionCard;
use Modules\Hr\Support\Desk\Cards\BadgesCard;
use Modules\Hr\Support\Desk\Cards\BirthdaysCard;
use Modules\Hr\Support\Desk\Cards\BoardMeetingCard;
use Modules\Hr\Support\Desk\Cards\CalendarCard;
use Modules\Hr\Support\Desk\Cards\ChecklistCard;
use Modules\Hr\Support\Desk\Cards\ClockCard;
use Modules\Hr\Support\Desk\Cards\ContractTypesCard;
use Modules\Hr\Support\Desk\Cards\DecisionsCard;
use Modules\Hr\Support\Desk\Cards\DepartmentsCard;
use Modules\Hr\Support\Desk\Cards\EndingContractsCard;
use Modules\Hr\Support\Desk\Cards\EventsCard;
use Modules\Hr\Support\Desk\Cards\HrCard;
use Modules\Hr\Support\Desk\Cards\JobLevelsCard;
use Modules\Hr\Support\Desk\Cards\LateCard;
use Modules\Hr\Support\Desk\Cards\LeaveBalanceCard;
use Modules\Hr\Support\Desk\Cards\MyLeavesCard;
use Modules\Hr\Support\Desk\Cards\NewsCard;
use Modules\Hr\Support\Desk\Cards\NextHolidayCard;
use Modules\Hr\Support\Desk\Cards\NoLeavesCard;
use Modules\Hr\Support\Desk\Cards\PendingRequestsCard;
use Modules\Hr\Support\Desk\Cards\TeamCard;
use Modules\Hr\Support\Desk\Cards\UpcomingLeavesCard;
use Modules\Hr\Support\Desk\Cards\WhoIsOutCard;

/**
 * The HR cards of the Desk: the old HR dashboard's tiles as Desk panels.
 *
 * Registered with the module registry (HrServiceProvider::registerDesk),
 * App\Support\Desk\Panels reads definitions() into its own catalogue, so an
 * HR card is placed, sized and removed like any other panel.
 * Ids are "hr-<key>"; every card but the notes is drawn by one component
 * (hr::desk.card) from its HrCard class, the notes by hr::desk.notes and
 * "Request leave" by hr::desk.request-leave.
 * Texts are hr_desk.cards.<key>.{title,description,tagline,empty,locked}.
 */
final class HrPanels implements DeskPanelSource
{
    public const string Prefix = 'hr-';

    /**
     * The personal notes card: a component of its own (it writes).
     */
    public const string Notes = 'hr-notes';

    /**
     * The "Request leave" card (D16): a component of its own (a small form
     * that only builds a link to the leave form).
     */
    public const string RequestLeave = 'hr-request-leave';

    /**
     * Weather, date and time: a component of its own (hr::desk.glance), not an HrCard.
     */
    public const string Glance = 'hr-glance';

    /**
     * @var list<class-string<HrCard>>
     */
    private const array Cards = [
        DecisionsCard::class,
        LateCard::class,
        NewsCard::class,
        EventsCard::class,
        CalendarCard::class,
        ClockCard::class,
        AttentionCard::class,
        LeaveBalanceCard::class,
        MyLeavesCard::class,
        NextHolidayCard::class,
        WhoIsOutCard::class,
        UpcomingLeavesCard::class,
        BirthdaysCard::class,
        TeamCard::class,
        PendingRequestsCard::class,
        ChecklistCard::class,
        BadgesCard::class,
        EndingContractsCard::class,
        DepartmentsCard::class,
        JobLevelsCard::class,
        ContractTypesCard::class,
        NoLeavesCard::class,
        BoardMeetingCard::class,
    ];

    /**
     * The starting Desk of the HR app's roles, in the order the cards appear
     * (role => [panel, size]): hc-hr's defaults per role family
     * (DashboardLayout WIDGETS shown by default, then FAMILY_WIDGETS), the
     * weather, date and time card first. Read by Panels after its own role layouts, so
     * a Tracking role a person also holds still wins.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    public const array RoleLayouts = [
        'HR-SYR' => [['hr-glance', 'M'], ['hr-late', 'XL'], ['hr-decisions', 'XL'], ['hr-my-leaves', 'M'], ['hr-news', 'M'], ['hr-board-meeting', 'M'], ['hr-who-is-out', 'M'], ['hr-ending-contracts', 'M']],
        'HR-ALP' => [['hr-glance', 'M'], ['hr-late', 'XL'], ['hr-decisions', 'XL'], ['hr-my-leaves', 'M'], ['hr-news', 'M'], ['hr-board-meeting', 'M'], ['hr-who-is-out', 'M'], ['hr-ending-contracts', 'M']],
        'HR-HMS' => [['hr-glance', 'M'], ['hr-late', 'XL'], ['hr-decisions', 'XL'], ['hr-my-leaves', 'M'], ['hr-news', 'M'], ['hr-board-meeting', 'M'], ['hr-who-is-out', 'M'], ['hr-ending-contracts', 'M']],
        'HR-DMS' => [['hr-glance', 'M'], ['hr-late', 'XL'], ['hr-decisions', 'XL'], ['hr-my-leaves', 'M'], ['hr-news', 'M'], ['hr-board-meeting', 'M'], ['hr-who-is-out', 'M'], ['hr-ending-contracts', 'M']],
        'HR-LAT' => [['hr-glance', 'M'], ['hr-late', 'XL'], ['hr-decisions', 'XL'], ['hr-my-leaves', 'M'], ['hr-news', 'M'], ['hr-board-meeting', 'M'], ['hr-who-is-out', 'M'], ['hr-ending-contracts', 'M']],
        'HR-TAR' => [['hr-glance', 'M'], ['hr-late', 'XL'], ['hr-decisions', 'XL'], ['hr-my-leaves', 'M'], ['hr-news', 'M'], ['hr-board-meeting', 'M'], ['hr-who-is-out', 'M'], ['hr-ending-contracts', 'M']],
        'general-manager' => [['hr-glance', 'M'], ['hr-late', 'XL'], ['hr-decisions', 'XL'], ['hr-my-leaves', 'M'], ['hr-news', 'M'], ['hr-board-meeting', 'M'], ['hr-who-is-out', 'M'], ['hr-ending-contracts', 'M']],
        'manager' => [['hr-glance', 'M'], ['hr-late', 'XL'], ['hr-decisions', 'XL'], ['hr-attention', 'L'], ['hr-my-leaves', 'M'], ['hr-news', 'M'], ['hr-board-meeting', 'M'], ['hr-who-is-out', 'M'], ['hr-team', 'S'], ['hr-next-holiday', 'S']],
        'employee' => [['hr-glance', 'M'], ['hr-late', 'XL'], ['hr-decisions', 'XL'], ['hr-attention', 'L'], ['hr-my-leaves', 'M'], ['hr-news', 'M'], ['hr-board-meeting', 'M'], ['hr-next-holiday', 'S']],
    ];

    /**
     * The HR card that stands for an HR page when it is dragged onto the Desk.
     *
     * @var array<string, string>
     */
    public const array RoutePanels = [
        'hr.news.index' => 'hr-news',
        'hr.contracts.index' => 'hr-ending-contracts',
        'hr.leave.team-calendar' => 'hr-team',
        'hr.statistics.index' => 'hr-departments',
        'hr.leave.holidays' => 'hr-next-holiday',
    ];

    /**
     * @var array<string, HrCard>|null
     */
    private ?array $cards = null;

    /**
     * Every HR card by Desk id.
     *
     * @return array<string, HrCard>
     */
    public function cards(): array
    {
        if ($this->cards !== null) {
            return $this->cards;
        }

        $this->cards = [];

        foreach (self::Cards as $class) {
            $card = app($class);
            $this->cards[self::Prefix.$card->key()] = $card;
        }

        return $this->cards;
    }

    /**
     * The card behind a Desk id, if the user is offered it.
     */
    public function forUser(User $user, string $id): ?HrCard
    {
        $card = $this->cards()[$id] ?? null;

        return $card !== null && ($user->isAdministrator() || $card->allows($user)) ? $card : null;
    }

    public static function isHrPanel(string $id): bool
    {
        return str_starts_with($id, self::Prefix);
    }

    /**
     * The Livewire component that draws an HR panel.
     */
    public static function componentFor(string $id): string
    {
        return match ($id) {
            self::Notes => 'hr::desk.notes',
            self::RequestLeave => 'hr::desk.request-leave',
            self::Glance => 'hr::desk.glance',
            default => 'hr::desk.card',
        };
    }

    public function owns(string $id): bool
    {
        return self::isHrPanel($id);
    }

    public function component(string $id): string
    {
        return self::componentFor($id);
    }

    public function kind(): string
    {
        return 'people';
    }

    /**
     * @return array<string, string>
     */
    public function routePanels(): array
    {
        return self::RoutePanels;
    }

    /**
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public function roleLayouts(): array
    {
        return self::RoleLayouts;
    }

    /**
     * The HR cards as Panels definitions (App\Support\Desk\Panels::definitions).
     *
     * @return array<string, array{icon: string, size: string, rows: int, register: string|null, allows: Closure(User): bool, title: string, description: string, locked: string, kind: string}>
     */
    public function definitions(): array
    {
        $definitions = [];

        foreach ($this->cards() as $id => $card) {
            $definitions[$id] = $this->definition($card->key(), $card->icon(), $card->size(), $card->height(), $card->register(), $card->allows(...));
        }

        $definitions[self::Notes] = $this->definition('notes', 'check', 'M', 4, null, fn (User $user): bool => true);
        $definitions[self::RequestLeave] = $this->definition('request-leave', 'cal', 'M', 4, 'hr.leave.index', RequestLeave::allows(...));
        // On everyone's home screen, as in hc-hr: the weather of a viewer without a work city just says so.
        $definitions[self::Glance] = $this->definition('glance', 'clock', 'M', 2, null, fn (User $user): bool => true);

        return $definitions;
    }

    /**
     * @param  Closure(User): bool  $allows
     * @return array{icon: string, size: string, rows: int, register: string|null, allows: Closure(User): bool, title: string, description: string, locked: string, kind: string}
     */
    private function definition(string $key, string $icon, string $size, int $rows, ?string $register, Closure $allows): array
    {
        return [
            'icon' => $icon,
            'size' => $size,
            'rows' => $rows,
            'register' => $register !== null && Route::has($register) ? $register : null,
            'allows' => $allows,
            'title' => "hr_desk.cards.{$key}.title",
            'description' => "hr_desk.cards.{$key}.description",
            'locked' => 'hr_desk.locked',
            'kind' => $this->kind(),
        ];
    }
}
