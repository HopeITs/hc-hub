<?php

use App\Livewire\Concerns\Desk\IsDeskPanel;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Modules\MediaRequests\Support\Desk\Cards\MediaCard;
use Modules\MediaRequests\Support\Desk\MediaPanels;

/**
 * A media card on the Desk ("media-…" panels, Modules\MediaRequests\Support\Desk\MediaPanels).
 * One component draws every card; its MediaCard class says what the card
 * holds, who is offered it and where its rows lead. Rows are computed, never
 * public state, and a card a person may no longer see draws nothing.
 */
new class extends Component {
    use IsDeskPanel;

    /**
     * The card's Desk item id ("media-waiting").
     */
    #[Locked]
    public string $card = '';

    public string $search = '';

    public function updatedSearch(): void
    {
        $this->page = 0;
    }

    #[Computed]
    public function source(): ?MediaCard
    {
        return app(MediaPanels::class)->forUser(auth()->user(), $this->card);
    }

    /**
     * @return list<array{label: string, value: string, tone: string}>
     */
    #[Computed]
    public function figures(): array
    {
        return $this->source?->figures(auth()->user()) ?? [];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function rows(): Collection
    {
        return $this->source?->rows(auth()->user(), $this->search) ?? new Collection;
    }

    /**
     * A row filters by its state (the badge).
     *
     * @return array<string, string>
     */
    protected function facetsOf(mixed $row): array
    {
        return is_array($row) && is_array($row['badge'] ?? null) && $row['badge']['label'] !== '' ? ['status' => $row['badge']['label']] : [];
    }
};
?>

@php
    $source = $this->source;
    $key = $source?->key() ?? \Illuminate\Support\Str::after($card, \Modules\MediaRequests\Support\Desk\MediaPanels::Prefix);
    $rows = $this->rows;
    $pg = $this->paginate($rows, self::PerPage);
    $register = $source?->route();
    $register = $register !== null && \Illuminate\Support\Facades\Route::has($register) ? $register : null;
@endphp

<x-desk.panel :empty="$source === null || $rows->isEmpty()"
    :id="$card"
    :title="__('media_requests_desk.cards.'.$key.'.title')"
    :facets="$pg['facets']"
    :register="$register"
    :size="$size"
    :cols="$gridCols"
    :height="$gridRows"
    :index="$index"
    :total="$total"
    :count="$rows->isNotEmpty() ? $rows->count() : null"
    search="search"
    :search-value="$search"
    class="dk-pagecard"
    data-media-card="{{ $key }}"
>
    @if ($source === null)
        <p class="dk-pempty">{{ __('media_requests_desk.unavailable') }}</p>
    @else
        <x-media-requests::desk.card-body
            :card="$card"
            :layout="$source->layout()"
            :figures="$this->figures"
            :pg="$pg"
            :fit="$this->fitAttributes($pg)"
            :empty="$search !== '' || $this->facets !== [] ? __('media_requests_desk.no_match') : $source->emptyText()"
        />
    @endif

    <x-slot:foot>
        <span class="dk-card-pager"><x-desk.pager :pg="$pg" /></span>
    </x-slot:foot>
</x-desk.panel>
