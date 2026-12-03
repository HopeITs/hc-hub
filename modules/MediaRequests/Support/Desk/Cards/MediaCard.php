<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Support\Desk\Cards;

use App\Support\Desk\Cards\PageCard;
use Modules\Core\Models\User;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaLists;

/**
 * One media card of the Desk ("media-<key>"). A PageCard in everything it
 * draws, offered by its own rule (allows) and reading its rows with the same
 * scopes as the module's pages, so a card never shows a request the page
 * would hide.
 */
abstract class MediaCard extends PageCard
{
    public function __construct(protected readonly MediaLists $lists) {}

    /**
     * The card's key: its Desk id is "media-<key>", its texts media_requests_desk.cards.<key>.*.
     */
    abstract public function key(): string;

    /**
     * Who is offered the card.
     */
    abstract public function allows(User $user): bool;

    public function icon(): string
    {
        return 'file';
    }

    public function size(): string
    {
        return 'M';
    }

    /**
     * Row units the card is tall when first placed.
     */
    public function height(): int
    {
        return 4;
    }

    public function emptyText(): string
    {
        return (string) __('media_requests_desk.cards.'.$this->key().'.empty');
    }

    /**
     * A request as a row: its title, then reference · who holds it, with its state as the badge.
     *
     * @return array{key: string, title: string, meta: string, badge: array{label: string, tone: string}|null, href: string, words: string, lead: array{kind: string, big: string, small: string, tone: string}|null, end: array{big: string, small: string}|null, bar: array{from: float, to: float, now: float|null, tone: string}|null}
     */
    protected function requestRow(MediaRequest $request): array
    {
        $holder = $this->lists->holderName($request);

        return $this->shaped(
            $this->row(
                'r'.$request->id,
                $request->title,
                implode(' · ', array_filter([$request->reference, $holder])),
                ['label' => $request->status->label($request->type), 'tone' => $this->lists->chipTone($request->status)],
                route('media-requests.show', $request),
                $request->reference,
            ),
            end: $request->needed_by === null ? null : ['big' => $request->needed_by->translatedFormat('j M')],
        );
    }
}
