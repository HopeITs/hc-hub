<x-desk.board data-test="risk-board">
    @php $boardPlaces = $this->placeLabelsFor(collect($this->boardColumns)->pluck('items')->flatten()); @endphp
    @foreach ($this->boardColumns as $column)
        <x-desk.board-column :label="$column['label']" :count="$column['count']" :key="$column['key']" wire:key="risk-column-{{ $column['key'] }}">
            @foreach ($column['items'] as $boardRisk)
                @php $boardClick = auth()->user()->can('update', $boardRisk) ? 'openEditModal('.$boardRisk->id.')' : null; @endphp
                <x-desk.board-card :click="$boardClick" wire:key="risk-card-{{ $boardRisk->id }}" data-test="risk-board-card-{{ $boardRisk->id }}">
                    <strong>{{ $boardRisk->name }}</strong>
                    <span class="dk-is">{{ $boardPlaces[$boardRisk->proposal_location_id] ?? $boardRisk->project?->name }}</span>
                </x-desk.board-card>
            @endforeach
        </x-desk.board-column>
    @endforeach
</x-desk.board>
