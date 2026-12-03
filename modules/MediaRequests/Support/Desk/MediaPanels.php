<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Desk;

use App\Support\Modules\Contracts\DeskPanelSource;
use Closure;
use Illuminate\Support\Facades\Route;
use Modules\Core\Models\User;
use Modules\MediaRequests\Support\Desk\Cards\MediaCard;
use Modules\MediaRequests\Support\Desk\Cards\MyRequestsCard;
use Modules\MediaRequests\Support\Desk\Cards\TeamWorkloadCard;
use Modules\MediaRequests\Support\Desk\Cards\WaitingOnMeCard;

/**
 * The Media Requests cards of the Desk: what the old app's home showed (my
 * open requests, what waits on me, the team's workload) as Desk panels.
 *
 * Registered with the module registry (MediaRequestsServiceProvider::registerDesk);
 * App\Support\Desk\Panels reads definitions() into its catalogue, so a card is
 * placed, sized and removed like any other. Ids are "media-<key>", all drawn by
 * one component (media-requests::desk.card) from their MediaCard class. Texts
 * are media_requests_desk.cards.<key>.{title,description,empty}.
 */
final class MediaPanels implements DeskPanelSource
{
    public const string Prefix = 'media-';

    /**
     * @var list<class-string<MediaCard>>
     */
    private const array Cards = [
        WaitingOnMeCard::class,
        MyRequestsCard::class,
        TeamWorkloadCard::class,
    ];

    /**
     * The media pages and the card that stands for each when dragged onto the Desk.
     *
     * @var array<string, string>
     */
    public const array RoutePanels = [
        'media-requests.index' => 'media-mine',
        'media-requests.approvals' => 'media-waiting',
        'media-requests.board' => 'media-workload',
    ];

    /**
     * @var array<string, MediaCard>|null
     */
    private ?array $cards = null;

    /**
     * Every media card by Desk id.
     *
     * @return array<string, MediaCard>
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
    public function forUser(User $user, string $id): ?MediaCard
    {
        $card = $this->cards()[$id] ?? null;

        return $card !== null && $card->allows($user) ? $card : null;
    }

    public function owns(string $id): bool
    {
        return str_starts_with($id, self::Prefix);
    }

    public function component(string $id): string
    {
        return 'media-requests::desk.card';
    }

    public function kind(): string
    {
        return 'work';
    }

    public function routePanels(): array
    {
        return self::RoutePanels;
    }

    /**
     * The Media Manager starts from the Media Team's desk.
     */
    public function roleLayouts(): array
    {
        return [
            'Media Manager' => [['needs', 'L'], ['overdue', 'L'], ['hr-attention', 'W'], ['hr-clock', 'M'], ['hr-decisions', 'L'], ['hr-late', 'L'], ['flow', 'XL'], ['deliverables', 'L'], ['coming', 'L'], ['tasks', 'XL'], ['projects', 'XL'], ['hr-leave-balance', 'L'], ['hr-news', 'L']],
        ];
    }

    /**
     * @return array<string, array{icon: string, size: string, rows: int, register: string|null, allows: Closure(User): bool, title: string, description: string, locked: string, kind: string}>
     */
    public function definitions(): array
    {
        $definitions = [];

        foreach ($this->cards() as $id => $card) {
            $definitions[$id] = [
                'icon' => $card->icon(),
                'size' => $card->size(),
                'rows' => $card->height(),
                'register' => Route::has($card->route()) ? $card->route() : null,
                'allows' => $card->allows(...),
                'title' => 'media_requests_desk.cards.'.$card->key().'.title',
                'description' => 'media_requests_desk.cards.'.$card->key().'.description',
                'locked' => 'media_requests_desk.locked',
                'kind' => $this->kind(),
            ];
        }

        return $definitions;
    }
}
