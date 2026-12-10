<?php

declare(strict_types=1);

namespace Modules\Hr\Support\Recruitment\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Hr\Models\RecruitmentRequest;

/**
 * Somebody added a note to a request (M3). Sent to the requester and to the
 * approver the request is waiting on, never to the author.
 */
class RecruitmentNoteAdded extends Notification implements NamesItsRecipient
{
    use Queueable;

    public function __construct(
        public RecruitmentRequest $request,
        public string $authorName,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return [InboxChannel::class, 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('hr_recruitment.notes.mail.note_subject', ['number' => $this->request->request_number]))
            ->line(__('hr_recruitment.notes.mail.note_line', [
                'number' => $this->request->request_number,
                'name' => $this->authorName,
            ]))
            ->action(__('hr_recruitment.notes.mail.open'), $this->url());
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $number = $this->request->request_number;

        return [
            'title' => [
                'en' => 'A note on a recruitment request',
                'ar' => 'ملاحظة على طلب توظيف',
            ],
            'body' => [
                'en' => "{$this->authorName} added a note to request {$number}.",
                'ar' => "أضاف {$this->authorName} ملاحظة على الطلب {$number}.",
            ],
            'url' => $this->url(),
        ];
    }

    private function url(): string
    {
        return route('hr.recruitment.requests.show', $this->request->getKey());
    }
}
