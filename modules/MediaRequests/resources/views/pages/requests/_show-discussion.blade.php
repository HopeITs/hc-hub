{{-- The conversation between the requester, the media team and the program manager. --}}
<x-ui.panel :title="__('media_requests.show.discussion')" :count="$r->comments->count()" data-test="request-discussion">
    <div class="flex flex-col gap-4 p-4">
        @forelse ($r->comments as $comment)
            <article class="flex flex-col gap-1" wire:key="comment-{{ $comment->id }}">
                <p class="flex flex-wrap items-baseline gap-x-2 text-xs text-secondary-medium dark:text-ink-muted">
                    <span class="font-semibold text-secondary-dark dark:text-ink">{{ $comment->author?->name ?? __('media_requests.show.former_member') }}</span>
                    <time class="tabular-nums" datetime="{{ $comment->created_at?->toIso8601String() }}">{{ $comment->created_at?->translatedFormat(__('formats.date')) }}</time>
                </p>
                <p class="text-sm break-words whitespace-pre-line" dir="auto">{{ $comment->body }}</p>
            </article>
        @empty
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('media_requests.show.no_comments') }}</p>
        @endforelse

        @can('comment', $r)
            <form wire:submit="sendComment" class="flex flex-col gap-2" data-test="comment-form">
                <x-ui.form-textarea wire:model="body" :label="__('media_requests.fields.message')" :help="__('media_requests.show.comment_hint')" rows="3" maxlength="2000" />
                <div class="flex justify-end">
                    @if (config('ui-switch.media'))
                        <x-button type="submit" icon="send" target="sendComment" data-test="send-comment">{{ __('media_requests.actions.send') }}</x-button>
                    @else
                        <x-ui.button type="submit" tone="primary" icon="paper-airplane" wire:loading.attr="disabled" wire:target="sendComment" data-test="send-comment">{{ __('media_requests.actions.send') }}</x-ui.button>
                    @endif
                </div>
            </form>
        @endcan
    </div>
</x-ui.panel>
