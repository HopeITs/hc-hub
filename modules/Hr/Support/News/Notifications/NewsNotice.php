<?php

declare(strict_types=1);

namespace Modules\Hr\Support\News\Notifications;

use Illuminate\Notifications\Notification;
use Modules\Hr\Models\News;
use Modules\Hr\Support\Recruitment\Notifications\InboxChannel;

/**
 * A news review notice to the hub inbox (hc-hr's NewsApprovalRequested and
 * NewsPublishedByManager): a title and a body from lang/{en,ar}/hr_news.php
 * `notify.<kind>`, in both languages, and the item's preview page.
 */
class NewsNotice extends Notification
{
    public function __construct(
        public News $news,
        public string $kind,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return [InboxChannel::class];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->both("hr_news.notify.{$this->kind}.title"),
            'body' => $this->both("hr_news.notify.{$this->kind}.body"),
            'comment' => $this->news->review_note,
            'url' => route('hr.news.preview', $this->news->getKey()),
        ];
    }

    /**
     * @return array{en: string, ar: string}
     */
    private function both(string $key): array
    {
        $author = $this->news->creator?->employee?->name ?? $this->news->creator?->email ?? '';

        return [
            'en' => __($key, ['title' => $this->news->title_en ?: $this->news->title_ar, 'author' => $author, 'reason' => (string) $this->news->review_note], 'en'),
            'ar' => __($key, ['title' => $this->news->title_ar, 'author' => $author, 'reason' => (string) $this->news->review_note], 'ar'),
        ];
    }
}
