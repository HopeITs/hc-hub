<?php

namespace Modules\Hr\Support\Recruitment\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Hr\Models\RecruitmentInterview;

/**
 * Tells a staff participant that an interview they are on was scheduled,
 * moved or cancelled, or that they were taken off it.
 *
 * A pointer, like RecruitmentApprovalAwaiting: a time and a link into the
 * system, where the interview — and its meeting link, for those allowed to
 * see it — is read live. No candidate details and no meeting link travel in
 * the mail or in the stored notification.
 */
class RecruitmentInterviewParticipantNotice extends Notification implements NamesItsRecipient, ShouldQueue
{
    use Queueable;

    public const SCHEDULED = 'scheduled';

    public const RESCHEDULED = 'rescheduled';

    public const CANCELLED = 'cancelled';

    public const REMOVED = 'removed';

    /** Held: evaluation is open and the reviewer's own is needed. */
    public const EVALUATION_OPEN = 'evaluation_open';

    public function __construct(
        public RecruitmentInterview $interview,
        public string $kind,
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
            ->subject(__('hr_recruitment.applicant_ui.interviews.notify.subject.'.$this->kind))
            ->line(__('hr_recruitment.applicant_ui.interviews.notify.line.'.$this->kind, ['when' => $this->when()]))
            ->action(__('hr_recruitment.applicant_ui.interviews.notify.open'), $this->url());
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => [
                'en' => __('hr_recruitment.applicant_ui.interviews.notify.subject.'.$this->kind, [], 'en'),
                'ar' => __('hr_recruitment.applicant_ui.interviews.notify.subject.'.$this->kind, [], 'ar'),
            ],
            'body' => [
                'en' => __('hr_recruitment.applicant_ui.interviews.notify.line.'.$this->kind, ['when' => $this->when()], 'en'),
                'ar' => __('hr_recruitment.applicant_ui.interviews.notify.line.'.$this->kind, ['when' => $this->when()], 'ar'),
            ],
            'url' => $this->url(),
        ];
    }

    private function when(): string
    {
        $timezone = $this->interview->timezone ?: config('app.timezone');

        return $this->interview->scheduled_at->copy()->setTimezone($timezone)->format('Y-m-d H:i').' ('.$timezone.')';
    }

    private function url(): string
    {
        $url = route('hr.recruitment.interviews.show', ['interviewId' => $this->interview->getKey()]);

        // Straight to the reviewer's own form.
        return $this->kind === self::EVALUATION_OPEN ? $url.'#my-evaluation' : $url;
    }
}
