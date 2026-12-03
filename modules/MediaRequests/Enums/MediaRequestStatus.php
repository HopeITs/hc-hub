<?php

declare(strict_types=1);

namespace Modules\MediaRequests\Enums;

/**
 * Where a media request is and, the point of the module, whose turn it is.
 * Every open status has exactly one owner; nothing waits on "someone".
 *
 * Stored in `media_requests.status` (and `return_to`) as the string value.
 */
enum MediaRequestStatus: string
{
    case ProgramApproval = 'pm_approval';
    case MediaApproval = 'mm_approval';
    case ToClaim = 'to_claim';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case InternalReview = 'int_review';
    case RequesterReview = 'req_review';
    case Production = 'production';
    case Delivery = 'delivery';
    /** LinkedIn posts: the photos are ready and wait for the text to be checked. */
    case TextReview = 'text_review';
    /** LinkedIn posts: everything is ready; the LinkedIn officer posts it. */
    case Publishing = 'publishing';
    case NeedsInfo = 'needs_info';
    case OnHold = 'on_hold';
    case Delivered = 'delivered';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    /**
     * Statuses that still wait for someone.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [
            self::ProgramApproval, self::MediaApproval, self::ToClaim, self::Assigned,
            self::InProgress, self::InternalReview, self::RequesterReview,
            self::Production, self::Delivery, self::NeedsInfo, self::OnHold,
            self::TextReview, self::Publishing,
        ];
    }

    /**
     * Statuses a request never leaves.
     *
     * @return list<self>
     */
    public static function closed(): array
    {
        return [self::Delivered, self::Rejected, self::Cancelled];
    }

    /**
     * Statuses in which the requester may still change the request directly.
     *
     * @return list<self>
     */
    public static function editable(): array
    {
        return [self::ProgramApproval, self::MediaApproval, self::NeedsInfo];
    }

    /**
     * Work runs against a planned date rather than a waiting clock.
     *
     * @return list<self>
     */
    public static function working(): array
    {
        return [self::InProgress, self::Production, self::Delivery];
    }

    /**
     * The stored values of a group of cases, for whereIn().
     *
     * @param  list<self>  $cases
     * @return list<string>
     */
    public static function values(array $cases): array
    {
        return array_map(fn (self $case): string => $case->value, $cases);
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    public function isClosed(): bool
    {
        return in_array($this, self::closed(), true);
    }

    /**
     * Who holds the request in this status: program_manager, media_manager, team,
     * assignee, pr, publisher or requester; null once closed or on hold (the
     * request's own held_by says whose side paused it).
     */
    public function owner(): ?string
    {
        return match ($this) {
            self::ProgramApproval => 'program_manager',
            self::MediaApproval, self::InternalReview => 'media_manager',
            self::ToClaim => 'team',
            self::Assigned, self::InProgress, self::Production, self::Delivery => 'assignee',
            self::TextReview => 'pr',
            self::Publishing => 'publisher',
            self::NeedsInfo, self::RequesterReview => 'requester',
            default => null,
        };
    }

    /**
     * wait | work | attn | done | stop: drives the chip colour.
     */
    public function tone(): string
    {
        return match ($this) {
            self::InProgress, self::Production, self::Delivery, self::Publishing => 'work',
            self::RequesterReview, self::NeedsInfo, self::OnHold => 'attn',
            self::Delivered => 'done',
            self::Rejected, self::Cancelled => 'stop',
            default => 'wait',
        };
    }

    /**
     * The label in the current language; production reads "In print" for a print request.
     */
    public function label(?string $type = null): string
    {
        if ($this === self::Production && $type === 'print') {
            return __('media_requests.status_production_print');
        }

        return __('media_requests.status.'.$this->value);
    }
}
