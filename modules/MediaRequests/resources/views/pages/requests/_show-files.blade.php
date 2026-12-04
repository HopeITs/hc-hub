{{-- Files by group (the requester's brief, the team's drafts and results), the links, and an HC_PACK request's files. --}}
@php
    $groups = ['brief', 'draft', 'result'];
    $files = $r->files()->with('uploader')->get()->groupBy(fn ($media): string => \Modules\MediaRequests\Support\MediaRequestFiles::groupOf($media->collection));
    $links = array_filter([
        'draft_link' => $r->draft_link,
        'result_link' => $r->result_link,
        'archive_link' => app(\Modules\MediaRequests\Support\MediaTeam::class)->seesArchive(auth()->user()) ? $r->archive_link : null,
    ]);
    $packFiles = $r->isPack() ? app(\Modules\MediaRequests\Support\HcPack::class)->find($r->pack_files ?? []) : collect();
@endphp

<x-ui.panel :title="__('media_requests.show.files')" data-test="request-files">
    <div class="flex flex-col gap-4 p-4">
        @foreach ($groups as $group)
            @php
                $inGroup = $files->get($group, collect());
            @endphp
            @continue($inGroup->isEmpty())

            <div class="flex flex-col gap-2" data-file-group="{{ $group }}">
                <p class="text-xs font-semibold text-secondary-medium dark:text-ink-muted">{{ __('media_requests.files.'.$group) }}</p>
                <ul class="flex flex-col gap-1">
                    @foreach ($inGroup as $media)
                        <li class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm" wire:key="file-{{ $media->id }}">
                            <flux:icon.paper-clip variant="micro" class="size-4 shrink-0" aria-hidden="true" />
                            <a class="min-w-0 break-all underline" dir="auto" href="{{ route('media-requests.files.download', [$r, $media]) }}" data-test="download-file">{{ $media->original_name }}</a>
                            @if (in_array($media->type, [\App\Enums\FileType::Jpg, \App\Enums\FileType::Png, \App\Enums\FileType::Pdf], true))
                                <a class="text-xs underline" href="{{ route('media-requests.files.download', [$r, $media, 'view' => 1]) }}" target="_blank" rel="noopener">{{ __('media_requests.files.preview') }}</a>
                            @endif
                            @if ($media->size !== null)
                                <span class="text-xs tabular-nums text-secondary-medium dark:text-ink-muted">{{ \Illuminate\Support\Number::fileSize($media->size, precision: 1) }}</span>
                            @endif
                            @if ($media->uploader)
                                <span class="text-xs text-secondary-medium dark:text-ink-muted">{{ $media->uploader->name }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach

        @foreach ($links as $column => $url)
            <div class="flex flex-wrap items-center gap-2 text-sm" data-link="{{ $column }}">
                <flux:icon.link variant="micro" class="size-4 shrink-0" aria-hidden="true" />
                <span class="text-xs font-semibold text-secondary-medium dark:text-ink-muted">{{ __('media_requests.files.'.$column) }}</span>
                <a class="min-w-0 break-all underline" dir="ltr" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $url }}</a>
            </div>
        @endforeach

        @if ($packFiles->isNotEmpty())
            <ul class="flex flex-col gap-1 text-sm" data-test="pack-files">
                @foreach ($packFiles as $file)
                    <li class="flex items-center gap-2"><flux:icon.document variant="micro" class="size-4 shrink-0" aria-hidden="true" /><span dir="ltr">{{ $file['name'] }}</span></li>
                @endforeach
            </ul>
        @endif

        @if ($files->isEmpty() && $links === [] && $packFiles->isEmpty())
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('media_requests.files.none') }}</p>
        @endif
    </div>
</x-ui.panel>
