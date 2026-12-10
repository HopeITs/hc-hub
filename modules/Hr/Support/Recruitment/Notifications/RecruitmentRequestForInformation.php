<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Hr\Models\RecruitmentRequest;
use Modules\Hr\Models\RecruitmentRequestNotifiedParty;

/**
 * A request was submitted and this person is told of it without being asked
 * to decide it (M3): an accountant of the request's city, or HR Syria.
 *
 * Like every recruitment mail, it carries the number and a link only.
 */
class RecruitmentRequestForInformation extends Notification implements NamesItsRecipient
{
    use Queueable;

    public function __construct(
        public RecruitmentRequest $request,
        public string $party = RecruitmentRequestNotifiedParty::ACCOUNTANT,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [InboxChannel::class, 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('hr_recruitment.notes.mail.information_subject', ['number' => $this->request->request_number]))
            ->line(__('hr_recruitment.notes.mail.information_line', ['number' => $this->request->request_number]))
            ->action(__('hr_recruitment.notes.mail.open'), $this->url())
            ->line(__('hr_recruitment.notes.mail.information_only'));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $number = $this->request->request_number;

        return [
            'title' => [
                'en' => 'A recruitment request for your information',
                'ar' => 'طلب توظيف للاطّلاع',
            ],
            'body' => [
                'en' => "Request {$number} was submitted. Nothing waits on you; you may read it and add a note.",
                'ar' => "أُرسل الطلب {$number}. لا يُنتظر منك قرار، ويمكنك الاطّلاع عليه وإضافة ملاحظة.",
            ],
            'party' => $this->party,
            'url' => $this->url(),
        ];
    }

    private function url(): string
    {
        return route('hr.recruitment.requests.show', $this->request->getKey());
    }
}
