<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Modules\Hr\Models\RecruitmentJobOffer;

/**
 * Scenario P5: the manager who asked for the position and HR Syria learn when
 * the offer goes to the candidate and what the candidate answered. No pay
 * figure in the text; the link opens the offer, where access (and the pay
 * gate) is checked again. Not queued, like the other recruitment notices.
 */
class RecruitmentOfferUpdated extends Notification implements NamesItsRecipient
{
    use Queueable;

    public const SENT = 'sent';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public function __construct(
        public RecruitmentJobOffer $offer,
        public string $event,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [InboxChannel::class];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $candidate = (string) $this->offer->application?->applicant?->full_name;
        $position = $this->offer->position;
        $title = fn (string $locale): string => (string) ($position?->getAttribute('title_'.$locale) ?? '');

        [$en, $ar] = match ($this->event) {
            self::SENT => [
                ['Job offer sent', "The job offer for {$title('en')} was sent to {$candidate}."],
                ['أُرسل العرض الوظيفي', "أُرسل العرض الوظيفي على منصب {$title('ar')} إلى {$candidate}."],
            ],
            self::ACCEPTED => [
                ['Job offer accepted', "{$candidate} accepted the job offer for {$title('en')}."],
                ['قُبل العرض الوظيفي', "قبل {$candidate} العرض الوظيفي على منصب {$title('ar')}."],
            ],
            default => [
                ['Job offer declined', "{$candidate} declined the job offer for {$title('en')}."],
                ['رُفض العرض الوظيفي', "رفض {$candidate} العرض الوظيفي على منصب {$title('ar')}."],
            ],
        };

        return [
            'title' => ['en' => $en[0], 'ar' => $ar[0]],
            'body' => ['en' => $en[1], 'ar' => $ar[1]],
            'url' => route('hr.recruitment.offers.show', ['offerId' => $this->offer->getKey()]),
        ];
    }
}
