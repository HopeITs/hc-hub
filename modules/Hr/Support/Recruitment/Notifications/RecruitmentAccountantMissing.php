<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Modules\Hr\Models\RecruitmentRequest;

/**
 * Nobody holds a finance position in the request's city, so no accountant
 * could be informed of it (M3). HR is told so the positions get fixed.
 */
class RecruitmentAccountantMissing extends Notification
{
    use Queueable;

    public function __construct(public RecruitmentRequest $request) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [InboxChannel::class];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $number = $this->request->request_number;

        return [
            'title' => [
                'en' => 'No accountant to inform',
                'ar' => 'لا يوجد محاسب لإعلامه',
            ],
            'body' => [
                'en' => "Nobody holds an active finance position in the city of request {$number}, so no accountant was told. Please check the positions.",
                'ar' => "لا أحد يشغل منصباً فعّالاً في القسم المالي في مدينة الطلب {$number}، فلم يُعلَم أي محاسب. يرجى مراجعة المناصب.",
            ],
            'url' => route('hr.recruitment.requests.show', $this->request->getKey()),
        ];
    }
}
