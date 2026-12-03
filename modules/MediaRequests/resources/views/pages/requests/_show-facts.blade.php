{{-- The request's facts: who, where, when, and the links the team sent. --}}
@php
    $facts = [
        ['label' => __('media_requests.fields.requester'), 'value' => $r->requester?->name],
        ['label' => __('media_requests.fields.program'), 'value' => $r->program?->name],
        ['label' => __('media_requests.fields.city'), 'value' => $r->city?->name],
        ['label' => __('media_requests.fields.item_code'), 'value' => $r->item_code, 'ltr' => true],
        ['label' => __('media_requests.fields.priority'), 'value' => $r->priority ? __('media_requests.priorities.'.$r->priority) : null],
        ['label' => __('media_requests.fields.needed_by'), 'value' => $date($r->needed_by)],
        ['label' => __('media_requests.fields.planned_for'), 'value' => $r->planned_for ? $date($r->planned_for) : null],
        ['label' => __('media_requests.fields.assignee'), 'value' => $r->assignee?->name ?? __('media_requests.show.unassigned')],
        ['label' => __('media_requests.fields.delivery_channel'), 'value' => $r->delivery_channel ? __('media_requests.delivery_channels.'.$r->delivery_channel) : null],
        ['label' => __('media_requests.fields.delivery_contact'), 'value' => $r->delivery_contact, 'ltr' => true],
        ['label' => __('media_requests.fields.revisions'), 'value' => $r->revisions > 0 ? (string) $r->revisions : null],
        ['label' => __('media_requests.fields.archive_name'), 'value' => $r->archive_name, 'ltr' => true],
        ['label' => __('media_requests.fields.created'), 'value' => $date($r->created_at)],
        ['label' => __('media_requests.fields.delivered_at'), 'value' => $r->delivered_at ? $date($r->delivered_at) : null],
    ];
@endphp

<x-ui.panel :title="__('media_requests.show.facts')" data-test="request-facts">
    <dl class="grid gap-4 p-4 @2xl/record:grid-cols-2">
        @foreach ($facts as $fact)
            @continue($fact['value'] === null || $fact['value'] === '')
            <div class="min-w-0">
                <dt class="text-xs font-semibold text-secondary-medium dark:text-ink-muted">{{ $fact['label'] }}</dt>
                <dd class="text-sm break-words" @if (! empty($fact['ltr'])) dir="ltr" @endif>{{ $fact['value'] }}</dd>
            </div>
        @endforeach

        @if ($r->rush_reason)
            <div class="min-w-0 @2xl/record:col-span-2">
                <dt class="text-xs font-semibold text-secondary-medium dark:text-ink-muted">{{ __('media_requests.fields.rush_reason') }}</dt>
                <dd class="text-sm break-words" dir="auto">{{ $r->rush_reason }}</dd>
            </div>
        @endif
    </dl>
</x-ui.panel>
