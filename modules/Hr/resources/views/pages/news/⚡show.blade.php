<?php

use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Modules\Hr\Enums\News\NewsState;
use Modules\Hr\Enums\News\NewsStatus;
use Modules\Hr\Models\News;
use Modules\Hr\Support\News\NewsApproval;
use Modules\Hr\Support\News\NewsFeed;

/**
 * One news item, announcement or event as a reader sees it. The same page
 * is the preview (hr.news.preview): whoever manages the item sees it there
 * before it goes out, with its state and audience above the text. Below,
 * a few other recent items this reader may see. HR reviews a manager's
 * pending item here: approve, or reject with a reason (NewsApproval).
 */
new #[Layout('layouts::desk'), Title('hr_news.titles.show')] class extends Component {
    #[Locked]
    public int $newsId;

    #[Locked]
    public bool $preview = false;

    /** Why HR rejects a manager's pending item (required to reject). */
    public string $reviewNote = '';

    public bool $showApproveModal = false;

    public bool $showRejectModal = false;

    public function mount(News $news): void
    {
        $this->preview = request()->routeIs('hr.news.preview');

        if (! ($this->preview && NewsApproval::canApprove(auth()->user(), $news))) {
            Gate::authorize($this->preview ? 'manage' : 'view', $news);
        }

        $this->newsId = (int) $news->id;
    }

    public function confirmApprove(): void
    {
        $this->approvableOrFail();
        $this->showApproveModal = true;
    }

    public function confirmReject(): void
    {
        $this->approvableOrFail();
        $this->validateReviewNote();
        $this->showRejectModal = true;
    }

    public function cancelConfirm(): void
    {
        $this->showApproveModal = false;
        $this->showRejectModal = false;
    }

    public function approve(): void
    {
        $this->showApproveModal = false;
        $this->showRejectModal = false;
        app(NewsApproval::class)->approve(auth()->user(), $this->approvableOrFail());
        $this->reviewNote = '';
        unset($this->news);
        Flux::toast(variant: 'success', text: __('hr_news.review.approved'));
    }

    public function reject(): void
    {
        $this->showApproveModal = false;
        $this->showRejectModal = false;
        $news = $this->approvableOrFail();
        $this->validateReviewNote();
        app(NewsApproval::class)->reject(auth()->user(), $news, $this->reviewNote);
        $this->reviewNote = '';
        unset($this->news);
        Flux::toast(variant: 'success', text: __('hr_news.review.rejected'));
    }

    private function approvableOrFail(): News
    {
        $news = News::query()->findOrFail($this->newsId);
        abort_unless(NewsApproval::canApprove(auth()->user(), $news), 403);

        return $news;
    }

    private function validateReviewNote(): void
    {
        $this->validate(
            ['reviewNote' => ['required', 'string', 'max:2000']],
            ['reviewNote.required' => __('hr_news.review.reason_required')],
            ['reviewNote' => __('hr_news.review.reason')],
        );
    }

    #[Computed]
    public function news(): News
    {
        return News::query()
            ->with(['tags:id,news_id,tag', 'audienceTargets:id,news_id,target_id'])
            ->findOrFail($this->newsId);
    }

    /**
     * @return Collection<int, News>
     */
    #[Computed]
    public function others(): Collection
    {
        return app(NewsFeed::class)->latestNews(auth()->user(), 4)
            ->reject(fn (News $item): bool => (int) $item->id === $this->newsId)
            ->take(3)
            ->values();
    }
}; ?>

@php
    $news = $this->news;
    $state = $news->state();
    $timing = $news->eventTiming();
    $cover = $news->coverUrl();
    $canManage = auth()->user()->can('manage', $news);
    $canReview = NewsApproval::canApprove(auth()->user(), $news);
    $stateTone = ['draft' => 'dk-warn', 'scheduled' => 'dk-act', 'published' => 'dk-good', 'expired' => 'dk-mute', 'archived' => 'dk-mute', 'pending' => 'dk-warn', 'rejected' => 'dk-bad'];
@endphp

<x-desk.register heading-id="hr-news-show-heading" :title="$news->localizedTitle()">
    <x-slot:actions>
        @if ($canManage)
            <a href="{{ route('hr.news.index') }}" wire:navigate class="dk-btn">{{ __('hr_news.show.all_items') }}</a>
            @can('update', $news)
                <a href="{{ route('hr.news.edit', $news) }}" wire:navigate class="hc-reveal dk-btn dk-primary"><x-desk.icon name="edit" /><span class="hc-reveal-label">{{ __('common.edit') }}</span></a>
            @endcan
        @endif
    </x-slot:actions>

    @if ($canReview)
        <section class="mb-6 grid max-w-3xl gap-3 rounded-xl border border-secondary-soft p-4 dark:border-line" aria-labelledby="hr-news-review-title" data-test="hr-news-review">
            <h2 id="hr-news-review-title" class="font-semibold">{{ __('hr_news.review.title') }}</h2>
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('hr_news.review.lead', ['author' => $news->creator?->employee?->name ?? $news->creator?->email ?? '']) }}</p>
            <x-ui.form-textarea :label="__('hr_news.review.reason')" wire:model="reviewNote" rows="3" maxlength="2000" :help="__('hr_news.review.reason_hint')" />
            <div class="flex flex-wrap gap-2">
                <x-button variant="primary" icon="check" wire:click="confirmApprove" data-test="hr-news-approve">{{ __('hr_news.review.approve') }}</x-button>
                <x-button variant="ghost" icon="x-mark" wire:click="confirmReject" data-test="hr-news-reject">{{ __('hr_news.review.reject') }}</x-button>
            </div>
        </section>
    @elseif ($canManage && $news->status === NewsStatus::Rejected && filled($news->review_note))
        <section class="mb-6 max-w-3xl rounded-xl border border-secondary-soft p-4 dark:border-line" data-test="hr-news-rejected-note">
            <h2 class="font-semibold">{{ __('hr_news.review.rejected_title') }}</h2>
            <p class="mt-1 whitespace-pre-line text-sm">{{ $news->review_note }}</p>
            <p class="mt-1 text-sm text-secondary-medium dark:text-ink-muted">{{ __('hr_news.review.rejected_hint') }}</p>
        </section>
    @endif

    <article class="grid max-w-3xl gap-6" dir="{{ $news->textDirection() }}">
        @if ($preview || $canManage || $canReview)
            <div class="flex flex-wrap items-center gap-2 text-sm" data-test="hr-news-manage-strip">
                <span class="dk-pill {{ $stateTone[$state->value] ?? 'dk-mute' }}">{{ __('hr_news.states.'.$state->value) }}</span>
                <span class="text-secondary-medium dark:text-ink-muted">
                    {{ __('hr_news.audience.'.$news->audience_type->value) }}@if ($news->audience_type->needsTargets()): {{ $news->audienceEntities()->pluck('name')->filter()->take(5)->implode('، ') }}@endif
                </span>
                @if ($preview && ! in_array($state, [NewsState::Published, NewsState::Expired], true))
                    <span class="text-secondary-medium dark:text-ink-muted">· {{ __('hr_news.show.preview_note') }}</span>
                @endif
            </div>
        @endif

        <p class="type-meta flex flex-wrap gap-x-3 text-secondary-medium dark:text-ink-muted">
            <span>{{ __('hr_news.types.'.$news->type->value) }}</span>
            @if ($news->published_at)
                <span class="tabular-nums">{{ $news->published_at->translatedFormat(__('formats.date')) }}</span>
            @endif
        </p>

        @if ($cover !== null)
            <img src="{{ $cover }}" alt="" class="max-h-96 w-full rounded-xl object-cover" />
        @endif

        @if ($news->isEvent() && $news->event_starts_at)
            <div class="rounded-lg border border-secondary-soft p-4 dark:border-line" data-test="hr-news-event">
                <p class="font-semibold">{{ __('hr_news.show.event_when') }}</p>
                <p class="tabular-nums">
                    {{ $news->event_starts_at->translatedFormat(__('formats.datetime')) }}
                    @if ($news->event_ends_at) — {{ $news->event_ends_at->translatedFormat(__('formats.datetime')) }}@endif
                </p>
                @if ($timing !== null)
                    <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('hr_news.show.timing.'.$timing) }}</p>
                @endif
            </div>
        @endif

        <div class="whitespace-pre-line leading-relaxed">{{ $news->localizedDescription() }}</div>

        @if ($news->tags->isNotEmpty())
            <p class="flex flex-wrap gap-2">
                @foreach ($news->tags as $tag)
                    <span class="dk-pill dk-mute">{{ $tag->tag }}</span>
                @endforeach
            </p>
        @endif
    </article>

    @if ($this->others->isNotEmpty())
        <section class="mt-10 max-w-3xl" aria-labelledby="hr-news-more">
            <h2 id="hr-news-more" class="mb-3 font-semibold">{{ __('hr_news.show.more') }}</h2>
            <ul class="grid gap-2">
                @foreach ($this->others as $item)
                    <li wire:key="other-{{ $item->id }}">
                        <a href="{{ route('hr.news.show', $item) }}" wire:navigate class="hover:underline" dir="auto">{{ $item->localizedTitle() }}</a>
                        <span class="type-meta text-secondary-medium dark:text-ink-muted tabular-nums">· {{ $item->published_at?->translatedFormat(__('formats.date_short')) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($canReview)
        <x-ui.confirm-modal
            wire:model="showApproveModal"
            close="cancelConfirm"
            tone="neutral"
            icon="check"
            :title="__('hr_news.review.confirm_approve_title')"
            :message="__('hr_news.review.confirm_approve_message')"
            confirm="approve"
            :confirm-label="__('hr_news.review.approve')"
            confirm-test="confirm-approve-news"
        />
        <x-ui.confirm-modal
            wire:model="showRejectModal"
            close="cancelConfirm"
            icon="x-mark"
            :title="__('hr_news.review.confirm_reject_title')"
            :message="__('hr_news.review.confirm_reject_message')"
            confirm="reject"
            :confirm-label="__('hr_news.review.reject')"
            confirm-test="confirm-reject-news"
        />
    @endif
</x-desk.register>
