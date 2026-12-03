{{--
    The chips other modules add to one day of calendar/index (leave,
    holidays…), from ShowsCalendarLayers::layerItemsByDay(). Included twice
    per day cell, around _item-chips: once for the layers that lead the day,
    once for the rest. Each chip takes its layer's tone ($layerToneClasses,
    defined in ⚡index.blade.php's top PHP block) and icon.

    @var \Carbon\CarbonImmutable $day
    @var array<string, list<array{layer: string, icon: string, tone: string, leads: bool, id: string, title: string, context: string|null, href: string|null}>> $items
    @var bool $leads
--}}
@foreach ($items[$day->toDateString()] ?? [] as $item)
    @continue($item['leads'] !== $leads)
    @php $chipLabel = $item['context'] === null ? $item['title'] : $item['title'].' · '.$item['context']; @endphp
    <div
        wire:key="calendar-layer-{{ $item['layer'] }}-{{ $item['id'] }}-{{ $day->toDateString() }}"
        class="flex items-center gap-1 rounded px-1.5 py-0.5 text-xs {{ $layerToneClasses[$item['tone']] ?? $layerToneClasses['neutral'] }}"
        data-tone="{{ $item['tone'] }}"
        title="{{ $chipLabel }}"
        data-test="calendar-layer-{{ $item['layer'] }}-{{ $item['id'] }}-{{ $day->toDateString() }}"
    >
        <flux:icon :name="$item['icon']" variant="micro" class="size-3 shrink-0" aria-hidden="true" />
        @if ($item['href'] === null)
            <span class="min-w-0 flex-1 truncate font-medium">{{ $chipLabel }}</span>
        @else
            <a href="{{ $item['href'] }}" wire:navigate x-on:click.stop class="min-w-0 flex-1 truncate font-medium hover:underline">{{ $chipLabel }}</a>
        @endif
    </div>
@endforeach
