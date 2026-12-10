<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Modules\Hr\Enums\RecruitmentApplicationStatus as Status;

/**
 * The manager who asked for a position learns a candidate was shortlisted,
 * reached the final list or was selected. The text names no candidate: the
 * link opens the applicant when he may see them, otherwise his own request.
 *
 * Not queued, like the other recruitment notices: the bell reads the database
 * row, and this deployment runs no queue worker.
 */
class RecruitmentCandidateStageChanged extends Notification implements NamesItsRecipient
{
    use Queueable;

    /** The stages the requester is told about. */
    public const STAGES = [Status::Shortlisted, Status::Finalist, Status::Selected];

    private const BODIES = [
        Status::Shortlisted => [
            'en' => 'A candidate was shortlisted for your recruitment request.',
            'ar' => 'أُدرج مرشح في القائمة المختصرة لطلب التوظيف الخاص بك.',
        ],
        Status::Finalist => [
            'en' => 'A candidate reached the final list for your recruitment request.',
            'ar' => 'وصل مرشح إلى القائمة النهائية لطلب التوظيف الخاص بك.',
        ],
        Status::Selected => [
            'en' => 'A candidate was selected for your recruitment request.',
            'ar' => 'تم اختيار مرشح لطلب التوظيف الخاص بك.',
        ],
    ];

    public function __construct(
        private readonly string $stage,
        private readonly string $url,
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
        return [
            'title' => ['en' => 'Candidate stage updated', 'ar' => 'تحديث مرحلة المرشح'],
            'body' => self::BODIES[$this->stage],
            'url' => $this->url,
        ];
    }
}
