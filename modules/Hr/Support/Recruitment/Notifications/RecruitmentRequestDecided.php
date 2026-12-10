<?php

namespace Modules\Hr\Support\Recruitment\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Hr\Enums\ApprovalDecision;
use Modules\Hr\Models\RecruitmentRequest;

/**
 * Telling the requester what became of their request.
 *
 * The reason an approver gave is often a judgement about a person, a budget or
 * a programme, so it stays inside the system: the database notification the
 * requester reads while signed in carries it, and the mail that travels
 * through somebody else's server does not. The mail says only that a decision
 * was made and where to read it.
 *
 * Delivered as it happens rather than queued. The database row is what the
 * bell in the application reads, and a queued notification is written only
 * when a worker runs — this deployment has none, so a queued notice is a
 * notice nobody receives. Five hundred jobs had piled up unprocessed before
 * anybody noticed. The rest of the application sends database and mail
 * synchronously for the same reason. Nothing here can cost an approval:
 * every dispatch goes through RecruitmentNotifier, which catches and logs.
 */
class RecruitmentRequestDecided extends Notification implements NamesItsRecipient
{
    use Queueable;

    public function __construct(
        public RecruitmentRequest $request,
        public int $decision,
        public ?string $comment = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [InboxChannel::class, 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('hr_recruitment.notify.decided_subject', ['number' => $this->request->request_number]))
            ->line(__('hr_recruitment.notify.decided_line', ['number' => $this->request->request_number]))
            ->action(__('hr_recruitment.notify.open_in_system'), $this->url());
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        [$en, $ar] = match ($this->decision) {
            ApprovalDecision::Approve->value => ['was approved', 'تمت الموافقة عليه'],
            ApprovalDecision::Reject->value => ['was rejected', 'رُفض'],
            default => ['was returned to you for changes', 'أُعيد إليك للتعديل'],
        };

        return [
            'title' => [
                'en' => 'A decision was made on your request',
                'ar' => 'صدر قرار على طلبك',
            ],
            'body' => [
                'en' => "Request {$this->request->request_number} {$en}.",
                'ar' => "الطلب {$this->request->request_number} {$ar}.",
            ],
            // Read while signed in, so it may carry what the mail may not.
            'comment' => $this->comment,
            'url' => $this->url(),
        ];
    }

    private function url(): string
    {
        return route('hr.recruitment.requests.show', $this->request->getKey());
    }
}
