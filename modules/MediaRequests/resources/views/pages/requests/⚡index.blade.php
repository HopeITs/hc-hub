<?php

use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\MediaRequests\Enums\MediaRequestStatus;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\MediaCatalog;

/*
 * The requests the signed-in person is part of: asked by them, assigned to
 * them, or for a program they approve (MediaRequest::involving). Everything on
 * it is also inside what MediaRequestPolicy::view allows. Route gate:
 * media-requests.view-own.
 */
new #[Layout('layouts::desk'), Title('media_requests.title')] class extends Component {
    use WithPagination;

    private const int PerPage = 15;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $stage = '';

    #[Url(except: '')]
    public string $service = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', MediaRequest::class);

        $this->normaliseFilters();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'stage', 'service'], true)) {
            $this->normaliseFilters();
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'stage', 'service']);
        $this->resetPage();
    }

    /**
     * @return array<string, string>
     */
    #[Computed]
    public function stageOptions(): array
    {
        $options = [
            '' => __('media_requests_lists.index.stages.all'),
            'open' => __('media_requests_lists.index.stages.open'),
            'closed' => __('media_requests_lists.index.stages.closed'),
        ];

        foreach (MediaRequestStatus::cases() as $status) {
            $options[$status->value] = $status->label();
        }

        return $options;
    }

    /**
     * @return array<string, string> service code => label
     */
    #[Computed]
    public function serviceOptions(): array
    {
        $catalog = app(MediaCatalog::class);

        return collect($catalog->services())
            ->mapWithKeys(fn (mixed $service, string $code): array => [$code => __('media_requests.services.'.$catalog->serviceKey($code))])
            ->all();
    }

    /**
     * @return array{open: int, delivered: int, total: int}
     */
    #[Computed]
    public function figures(): array
    {
        $byStatus = MediaRequest::query()->involving(auth()->user())
            ->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        $open = collect(MediaRequestStatus::values(MediaRequestStatus::open()))->sum(fn (string $status): int => (int) ($byStatus[$status] ?? 0));

        return [
            'open' => $open,
            'delivered' => (int) ($byStatus[MediaRequestStatus::Delivered->value] ?? 0),
            'total' => (int) $byStatus->sum(),
        ];
    }

    #[Computed]
    public function requests(): \Illuminate\Pagination\LengthAwarePaginator
    {
        return MediaRequest::query()
            ->with(['requester', 'assignee', 'program'])
            ->involving(auth()->user())
            ->matching($this->search)
            ->inStage($this->stage)
            ->when($this->service !== '', fn ($query) => $query->where('service', $this->service))
            ->latest('id')
            ->paginate(self::PerPage);
    }

    private function normaliseFilters(): void
    {
        if (! array_key_exists($this->stage, $this->stageOptions)) {
            $this->stage = '';
        }

        if ($this->service !== '' && ! array_key_exists($this->service, $this->serviceOptions)) {
            $this->service = '';
        }
    }
};
?>

@php
    $requests = $this->requests;
    $figures = $this->figures;
    $hasFilters = $search !== '' || $stage !== '' || $service !== '';
@endphp

<x-desk.register heading-id="media-requests-heading" :title="__('media_requests.title')" :count="$requests->total()">
    <x-slot:figures>
        @foreach ($figures as $figureKey => $figureCount)
            <span data-figure="{{ $figureKey }}">{{ __('media_requests_lists.index.figures.'.$figureKey) }} <b class="dk-num">{{ $figureCount }}</b></span>@unless ($loop->last) · @endunless
        @endforeach
    </x-slot:figures>

    <x-slot:filters>
        <x-ui.filter-bar
            :chips="[
                ['label' => __('desk.search'), 'value' => $search, 'clear' => 'search'],
                ['label' => __('media_requests_lists.index.stage'), 'value' => $stage === '' ? '' : ($this->stageOptions[$stage] ?? ''), 'clear' => 'stage'],
                ['label' => __('media_requests_lists.index.service'), 'value' => $this->serviceOptions[$service] ?? '', 'clear' => 'service'],
            ]"
        >
            <x-slot:search>
                <x-desk.register-search id="media-requests-search" :label="__('media_requests_lists.index.search')" :placeholder="__('media_requests_lists.index.search')" wire:model.live.debounce.300ms="search" />
            </x-slot:search>

            <x-ui.header-filter-select id="media-requests-stage" :label="__('media_requests_lists.index.stage')" wire:model.live="stage" :value="$stage">
                @foreach ($this->stageOptions as $stageValue => $stageLabel)
                    <option value="{{ $stageValue }}">{{ $stageLabel }}</option>
                @endforeach
            </x-ui.header-filter-select>

            <x-ui.header-filter-select id="media-requests-service" :label="__('media_requests_lists.index.service')" wire:model.live="service" :value="$service">
                <option value="">{{ __('media_requests_lists.index.all_services') }}</option>
                @foreach ($this->serviceOptions as $serviceCode => $serviceLabel)
                    <option value="{{ $serviceCode }}">{{ $serviceLabel }}</option>
                @endforeach
            </x-ui.header-filter-select>
        </x-ui.filter-bar>
    </x-slot:filters>

    <x-slot:actions>
        @can('create', \Modules\MediaRequests\Models\MediaRequest::class)
            <x-ui.button tone="primary" icon="plus" :href="route('media-requests.create')" wire:navigate data-test="new-media-request" data-quick-create>{{ __('media_requests.actions.new') }}</x-ui.button>
        @endcan
    </x-slot:actions>

    @include('media-requests::pages.requests._index-table', ['requests' => $requests, 'hasFilters' => $hasFilters])
</x-desk.register>
