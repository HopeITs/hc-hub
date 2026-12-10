<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Scenario P3: the governorate's HR (who may open the application) and the
 * manager who asked for the position learn that a public application came in.
 * No applicant detail in the text; the link opens the applicant, where access
 * is checked again. Not queued, like the other recruitment notices.
 */
class RecruitmentApplicationReceived extends Notification implements NamesItsRecipient
{
    use Queueable;

    public function __construct(public int $applicantId) {}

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
        return [
            'title' => ['en' => 'New recruitment application', 'ar' => 'طلب توظيف جديد'],
            'body' => ['en' => 'A new application is ready to review.', 'ar' => 'وصل طلب تقديم جديد للمراجعة.'],
            'url' => route('hr.recruitment.applicants.show', ['applicantId' => $this->applicantId]),
        ];
    }
}
