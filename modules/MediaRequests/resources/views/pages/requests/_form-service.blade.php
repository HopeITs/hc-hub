{{-- Step 1: the service, then its type. Picking a type goes straight on to its questions. --}}
@error('service')
    <x-ui.alert tone="danger" role="alert">{{ $message }}</x-ui.alert>
@enderror

<div class="grid gap-4 @3xl/form:grid-cols-2" data-test="service-picker">
    @foreach ($catalog->requestServices() as $svc)
        @php
            $key = $catalog->serviceKey($svc);
        @endphp

        <x-ui.panel :title="__('media_requests.services.'.$key)" :subtitle="__('media_requests.service_hints.'.$key)" wire:key="service-{{ $svc }}">
            <div class="flex flex-col gap-2 p-4">
                @foreach ($catalog->types($svc) as $kind)
                    <x-ui.button type="button" class="w-full justify-start text-start" wire:click="pick('{{ $svc }}', '{{ $kind }}')" data-test="pick-{{ $svc }}-{{ $kind }}">
                        <span class="flex flex-col items-start">
                            <span class="font-semibold">{{ __('media_requests.types.'.$kind) }}</span>
                            <span class="text-xs font-normal text-secondary-medium dark:text-ink-muted">{{ __('media_requests.type_hints.'.$key.'.'.$kind) }}</span>
                        </span>
                    </x-ui.button>
                @endforeach
            </div>
        </x-ui.panel>
    @endforeach
</div>
