<?php

declare(strict_types=1);

namespace Modules\Hr\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Modules\Hr\Models\BoardMeeting;

/**
 * The published minutes of a board meeting: a link to read and print them.
 * The hub has no PDF renderer, so no PDF is attached (the HR app attached one).
 */
class BoardMinutesMail extends Mailable
{
    use Queueable;

    public function __construct(public readonly BoardMeeting $meeting) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'محضر اجتماع مجلس الإدارة رقم '.$this->meeting->number.' | Board meeting minutes no. '.$this->meeting->number);
    }

    public function content(): Content
    {
        return new Content(markdown: 'hr::mail.board.minutes', with: [
            'number' => $this->meeting->number,
            'dateAr' => $this->startsAt('ar', 'l j F Y'),
            'dateEn' => $this->startsAt('en', 'l, j F Y'),
            'url' => route('hr.board.meetings.show', ['meeting' => $this->meeting->id]),
            'printUrl' => route('hr.board.meetings.print', ['meeting' => $this->meeting->id]),
        ]);
    }

    /**
     * The meeting date in one language's day and month names; a copy is localized, so the
     * model's own date keeps its locale.
     */
    private function startsAt(string $locale, string $format): string
    {
        $date = $this->meeting->starts_at->copy();
        $date->locale($locale);

        return $date->translatedFormat($format);
    }
}
