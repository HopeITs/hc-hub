<?php

use App\Enums\MediaCollection;
use App\Models\Media;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Modules\Core\Models\City;
use Modules\Core\Models\Program;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaTeam;

/*
 * The request files as folders: program, then governorate, then the request
 * and what is inside it (MediaRequest::visibleTo, the same rule as the policy,
 * so everyone sees only the requests they may open). Read only: the files are
 * listed and downloaded by the request page's own partial and controller. Route
 * gate: media-requests.view-own.
 */
new #[Layout('layouts::desk'), Title('media_requests_drive.title')] class extends Component {
    private const int SearchLimit = 40;

    #[Url(as: 'p', except: null)]
    public ?int $program = null;

    #[Url(as: 'c', except: null)]
    public ?int $city = null;

    #[Url(as: 'r', except: null)]
    public ?int $request = null;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', MediaRequest::class);
    }

    public function open(string $level, int $id): void
    {
        match ($level) {
            'program' => [$this->program, $this->city, $this->request] = [$id, null, null],
            'city' => [$this->city, $this->request] = [$id, null],
            'request' => $this->request = $id,
            default => null,
        };

        $this->search = '';
    }

    public function up(string $level): void
    {
        match ($level) {
            'root' => [$this->program, $this->city, $this->request] = [null, null, null],
            'program' => [$this->city, $this->request] = [null, null],
            'city' => $this->request = null,
            default => null,
        };

        $this->search = '';
    }

    public function openFound(int $id): void
    {
        $found = $this->visible()->find($id, ['id', 'program_id', 'city_id']);

        if ($found === null) {
            return;
        }

        [$this->program, $this->city, $this->request] = [$found->program_id, $found->city_id, $found->id];
        $this->search = '';
    }

    #[Computed]
    public function programFolder(): ?Program
    {
        return $this->program !== null ? Program::query()->find($this->program) : null;
    }

    #[Computed]
    public function cityFolder(): ?City
    {
        return $this->city !== null ? City::query()->find($this->city) : null;
    }

    #[Computed]
    public function openRequest(): ?MediaRequest
    {
        return $this->request !== null
            ? $this->visible()->with(['program', 'city'])->find($this->request)
            : null;
    }

    #[Computed]
    public function searching(): bool
    {
        return trim($this->search) !== '';
    }

    /**
     * Requests of any folder whose reference or title matches.
     *
     * @return Collection<int, MediaRequest>
     */
    #[Computed]
    public function found(): Collection
    {
        if (! $this->searching) {
            return collect();
        }

        return $this->visible()->with(['program', 'city'])->matching($this->search)->latest('id')->limit(self::SearchLimit)->get();
    }

    /**
     * The folders at this level: name, requests inside and files inside. Counted
     * in the database, grouped, never request by request.
     *
     * @return Collection<int, array{level: string, id: int, name: string, sub: string|null, requests: int|null, files: int}>
     */
    #[Computed]
    public function folders(): Collection
    {
        if ($this->openRequest !== null) {
            return collect();
        }

        return match (true) {
            $this->programFolder === null => $this->groupedFolders('program_id', 'program', Program::class),
            $this->cityFolder === null => $this->groupedFolders('city_id', 'city', City::class),
            default => $this->requestFolders(),
        };
    }

    /**
     * @return Builder<MediaRequest>
     */
    private function visible(): Builder
    {
        return MediaRequest::query()->visibleTo(auth()->user());
    }

    /**
     * The requests of the open program and governorate, narrowed to what is open so far.
     *
     * @return Builder<MediaRequest>
     */
    private function inside(): Builder
    {
        return $this->visible()
            ->when($this->programFolder, fn ($query, Program $program) => $query->where('program_id', $program->id))
            ->when($this->cityFolder, fn ($query, City $city) => $query->where('city_id', $city->id));
    }

    /**
     * @param  class-string<Program|City>  $model
     * @return Collection<int, array{level: string, id: int, name: string, sub: string|null, requests: int|null, files: int}>
     */
    private function groupedFolders(string $column, string $level, string $model): Collection
    {
        $requests = $this->inside()->whereNotNull($column)
            ->selectRaw("{$column} as folder_id, count(*) as aggregate")->groupBy($column)->pluck('aggregate', 'folder_id');

        $files = Media::query()
            ->joinSub($this->inside()->whereNotNull($column)->select(['id', $column]), 'folder_requests', 'folder_requests.id', '=', 'media.mediable_id')
            ->where('media.mediable_type', (new MediaRequest)->getMorphClass())
            ->whereIn('media.collection', $this->requestCollections())
            ->selectRaw("folder_requests.{$column} as folder_id, count(*) as aggregate")->groupBy("folder_requests.{$column}")
            ->pluck('aggregate', 'folder_id');

        return $model::query()->whereIn('id', $requests->keys())->get()
            ->sortBy(fn (Program|City $folder): string => (string) $folder->code)
            ->map(fn (Program|City $folder): array => [
                'level' => $level,
                'id' => $folder->id,
                'name' => trim($folder->code.' '.$folder->name),
                'sub' => null,
                'requests' => (int) $requests[$folder->id],
                'files' => (int) ($files[$folder->id] ?? 0),
            ])->values();
    }

    /**
     * @return Collection<int, array{level: string, id: int, name: string, sub: string|null, requests: int|null, files: int}>
     */
    private function requestFolders(): Collection
    {
        $seesArchive = app(MediaTeam::class)->seesArchive(auth()->user());

        return $this->inside()->withCount('files')
            ->get(['id', 'reference', 'title', 'draft_link', 'result_link', 'archive_link'])
            ->sortByDesc('id')
            ->map(fn (MediaRequest $request): array => [
                'level' => 'request',
                'id' => $request->id,
                'name' => $request->reference,
                'sub' => $request->title,
                'requests' => null,
                'files' => $request->files_count + count(array_filter([$request->draft_link, $request->result_link, $seesArchive ? $request->archive_link : null])),
            ])->values();
    }

    /**
     * @return list<string>
     */
    private function requestCollections(): array
    {
        return array_map(
            fn (MediaCollection $collection): string => $collection->value,
            array_values(array_filter(MediaCollection::cases(), fn (MediaCollection $collection): bool => $collection->isMediaRequestOnly())),
        );
    }
};
?>

@php
    $program = $this->programFolder;
    $city = $this->cityFolder;
    $openRequest = $this->openRequest;
    $folderLabel = fn (Program|City $folder): string => trim($folder->code.' '.$folder->name);
    $card = 'flex w-full flex-col gap-1 rounded-lg border border-secondary-light bg-white p-4 text-start shadow-xs transition hover:border-primary dark:border-ink-muted/30 dark:bg-transparent';
    $muted = 'text-xs text-secondary-medium dark:text-ink-muted';
@endphp

<x-desk.register heading-id="media-drive-heading" :title="__('media_requests_drive.title')">
    <x-slot:figures>{{ __('media_requests_drive.lead') }}</x-slot:figures>

    <x-slot:search>
        <x-desk.register-search id="media-drive-search" :label="__('media_requests_drive.search')" :placeholder="__('media_requests_drive.search')" wire:model.live.debounce.300ms="search" />
    </x-slot:search>

    <nav class="mb-4 flex flex-wrap items-center gap-2 text-sm" aria-label="{{ __('media_requests_drive.where') }}" data-test="drive-crumbs">
        <button type="button" class="underline" wire:click="up('root')">{{ __('media_requests_drive.all') }}</button>
        @if ($program)
            <flux:icon.chevron-right variant="micro" class="size-4 rtl:rotate-180" aria-hidden="true" />
            <button type="button" class="underline" dir="auto" wire:click="up('program')">{{ $folderLabel($program) }}</button>
        @endif
        @if ($city)
            <flux:icon.chevron-right variant="micro" class="size-4 rtl:rotate-180" aria-hidden="true" />
            <button type="button" class="underline" dir="auto" wire:click="up('city')">{{ $folderLabel($city) }}</button>
        @endif
        @if ($openRequest)
            <flux:icon.chevron-right variant="micro" class="size-4 rtl:rotate-180" aria-hidden="true" />
            <span class="font-semibold" dir="ltr">{{ $openRequest->reference }}</span>
        @endif
    </nav>

    @if ($this->searching)
        @if ($this->found->isEmpty())
            <x-ui.empty-state icon="inbox" :heading="__('media_requests_drive.none')" :body="__('common.change_the_search_or_filters_and_try_again')" />
        @else
            <ul class="grid gap-3 @lg:grid-cols-3" data-test="drive-found">
                @foreach ($this->found as $found)
                    <li wire:key="found-{{ $found->id }}">
                        <button type="button" class="{{ $card }}" wire:click="openFound({{ $found->id }})" data-test="drive-found-item">
                            <span class="text-sm font-semibold" dir="ltr">{{ $found->reference }}</span>
                            <span class="text-sm" dir="auto">{{ $found->title }}</span>
                            <span class="{{ $muted }}" dir="auto">{{ trim($found->program?->name.' / '.$found->city?->name, ' /') }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif
    @elseif ($openRequest)
        <div class="flex flex-col gap-4" data-test="drive-request">
            <div class="flex flex-wrap items-center gap-3">
                <h2 class="text-base font-semibold" dir="auto">{{ $openRequest->title }}</h2>
                @if (config('ui-switch.media'))
                    <x-status :tone="$openRequest->status->tone()" :label="$openRequest->status->label($openRequest->type)" />
                @else
                <x-ui.chip :tone="app(\Modules\MediaRequests\Support\MediaLists::class)->chipTone($openRequest->status)">{{ $openRequest->status->label($openRequest->type) }}</x-ui.chip>
                @endif
                <x-ui.button tone="ghost" size="sm" icon="eye" :href="route('media-requests.show', $openRequest)" wire:navigate>{{ __('media_requests_drive.open_request') }}</x-ui.button>
            </div>

            @include('media-requests::pages.requests._show-files', ['r' => $openRequest])
        </div>
    @else
        @if ($this->folders->isEmpty())
            <x-ui.empty-state icon="inbox" :heading="__('media_requests_drive.none')" :body="__('media_requests_drive.none_body')" />
        @else
            <ul class="grid gap-3 @lg:grid-cols-3" data-test="drive-folders">
                @foreach ($this->folders as $folder)
                    <li wire:key="folder-{{ $folder['level'] }}-{{ $folder['id'] }}">
                        <button type="button" class="{{ $card }}" wire:click="open('{{ $folder['level'] }}', {{ $folder['id'] }})" data-test="drive-folder">
                            <span class="flex items-center gap-2 text-sm font-semibold">
                                <flux:icon.folder variant="micro" class="size-4 shrink-0" aria-hidden="true" />
                                <span dir="auto">{{ $folder['name'] }}</span>
                            </span>
                            @if ($folder['sub'])
                                <span class="text-sm" dir="auto">{{ $folder['sub'] }}</span>
                            @endif
                            <span class="{{ $muted }}">
                                @if ($folder['requests'] !== null){{ trans_choice('media_requests_drive.requests_count', $folder['requests'], ['n' => $folder['requests']]) }} · @endif{{ trans_choice('media_requests_drive.files_count', $folder['files'], ['n' => $folder['files']]) }}
                            </span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</x-desk.register>
