{{-- What was asked: the answers to the type's questions, then the brief. --}}
@php
    $summary = $catalog->summary($r->service, $r->type, $r->answers ?? []);
@endphp

@if ($summary !== [] || $r->description)
    <x-ui.panel :title="__('media_requests.show.answers')" data-test="request-answers">
        <dl class="grid gap-4 p-4 @2xl/record:grid-cols-2">
            @foreach ($summary as $row)
                <div class="min-w-0">
                    <dt class="text-xs font-semibold text-secondary-medium dark:text-ink-muted">{{ $row['label'] }}</dt>
                    <dd class="text-sm break-words whitespace-pre-line" dir="auto">{{ $row['value'] }}</dd>
                </div>
            @endforeach

            @if ($r->description)
                <div class="min-w-0 @2xl/record:col-span-2">
                    <dt class="text-xs font-semibold text-secondary-medium dark:text-ink-muted">{{ __('media_requests.fields.description') }}</dt>
                    <dd class="text-sm break-words whitespace-pre-line" dir="auto">{{ $r->description }}</dd>
                </div>
            @endif
        </dl>
    </x-ui.panel>
@endif
