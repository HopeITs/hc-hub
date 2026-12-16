{{--
    The asset show page's Details tab: identity, location, purchase, specs and
    the asset's own notes, as cards of label / value rows. Included by
    ⚡show.blade.php with $record. The price row exists only when
    purchasePriceFor() answers (a user who may manage the asset); the price
    columns are never read directly.
--}}
@use('Modules\Core\Models\Program')

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $date = fn (?\DateTimeInterface $value): ?string => $value === null ? null : \Illuminate\Support\Carbon::instance($value)->translatedFormat(__('formats.date'));
    $price = $record->purchasePriceFor(auth()->user());
    $field = fn (string $key): string => __('inventory.assets.form.fields.'.$key);

    $cards = [
        'identity' => [
            ['label' => $field('category_id'), 'value' => $record->category->name],
            ['label' => $field('brand'), 'value' => $record->brand],
            ['label' => $field('model'), 'value' => $record->model],
            ['label' => $field('serial_number'), 'value' => $record->serial_number, 'dir' => 'ltr'],
            ['label' => $field('condition'), 'value' => $record->condition->label()],
        ],
        'location' => [
            ['label' => $field('city_id'), 'value' => $record->city->name],
            ['label' => $field('center_id'), 'value' => $record->center?->name],
            ['label' => $field('program_id'), 'value' => Program::nameOf($record->program_id) ?: null],
        ],
        'purchase' => [
            ['label' => $field('purchased_at'), 'value' => $date($record->purchased_at)],
            ['label' => $field('entered_at'), 'value' => $date($record->entered_at)],
            ['label' => $field('invoice_number'), 'value' => $record->invoice_number, 'dir' => 'ltr'],
            ...($price === null ? [] : [[
                'label' => $field('purchase_price'),
                'value' => number_format((float) $price['amount'], 2).($price['currency'] !== null ? ' '.$price['currency'] : ''),
                'dir' => 'ltr',
                'test' => 'price-row',
            ]]),
        ],
    ];

    $specs = [];

    if ($record->category->has_specs && is_array($record->specs)) {
        foreach (['cpu', 'gpu', 'ram', 'hdd', 'ssd'] as $key) {
            if (filled($record->specs[$key] ?? null)) {
                $specs[] = ['label' => $field($key), 'value' => (string) $record->specs[$key], 'dir' => 'ltr'];
            }
        }
    }

    if ($specs !== []) {
        $cards['specs'] = $specs;
    }
@endphp

<div class="grid items-start gap-4 @2xl/show:grid-cols-2" data-test="asset-details">
    @foreach ($cards as $card => $rows)
        <x-card :title="__('inventory.assets.show.cards.'.$card)" data-card="{{ $card }}">
            <dl class="grid gap-3">
                @foreach ($rows as $row)
                    <div class="flex flex-col gap-0.5" @isset($row['test']) data-test="{{ $row['test'] }}" @endisset>
                        <dt class="type-label">{{ $row['label'] }}</dt>
                        <dd dir="{{ $row['dir'] ?? 'auto' }}" class="min-w-0 break-words">
                            @if (filled($row['value']))
                                {{ $row['value'] }}
                            @else
                                <span class="{{ $muted }}">—</span>
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>
        </x-card>
    @endforeach

    @if (filled($record->notes))
        <x-card :title="__('inventory.assets.show.cards.notes')" class="@2xl/show:col-span-2" data-card="notes">
            <p class="whitespace-pre-line break-words" dir="auto">{{ $record->notes }}</p>
        </x-card>
    @endif
</div>
