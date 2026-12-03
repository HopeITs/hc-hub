{{-- Step 1: the service, then its type. Picking a type goes straight on to its questions. --}}
@php
    $serviceIcons = ['001' => 'paint-brush', '002' => 'camera', '003' => 'video-camera', '004' => 'megaphone'];
    $typeIcons = ['new' => 'pencil', 'edit' => 'pencil-square', 'print' => 'printer', 'production' => 'cube', 'shoot' => 'camera', 'export' => 'arrow-down-tray', 'post' => 'paper-airplane'];
@endphp

@error('service')
    <x-ui.alert tone="danger" role="alert">{{ $message }}</x-ui.alert>
@enderror

<div class="flex flex-col gap-5" x-data="{ svc: @js($service) }" data-test="service-picker">
    <div class="grid grid-cols-2 gap-3 @3xl/form:grid-cols-4" role="radiogroup" aria-label="{{ __('media_requests.form.steps.service') }}">
        @foreach ($catalog->requestServices() as $svc)
            @php
                $key = $catalog->serviceKey($svc);
                $svcTypes = $catalog->types($svc);
                $onlyType = count($svcTypes) === 1 ? $svcTypes[0] : null;
                $onClick = "svc = '".$svc."'".($onlyType !== null ? "; \$wire.pick('".$svc."', '".$onlyType."')" : '');
            @endphp

            <x-ui.option-card
                layout="tile"
                :icon="$serviceIcons[$svc] ?? 'document'"
                :title="__('media_requests.services.'.$key)"
                :selected="null"
                role="radio"
                x-bind:aria-checked="svc === '{{ $svc }}'"
                x-on:click="{{ $onClick }}"
                data-test="service-{{ $svc }}"
                wire:key="service-{{ $svc }}"
            />
        @endforeach
    </div>

    @foreach ($catalog->requestServices() as $svc)
        @php
            $key = $catalog->serviceKey($svc);
        @endphp

        <div class="wizard-in flex flex-col gap-3" x-show="svc === '{{ $svc }}'" x-cloak wire:key="service-types-{{ $svc }}">
            <p class="text-sm text-secondary-medium dark:text-ink-muted">{{ __('media_requests.service_hints.'.$key) }}</p>

            <div class="grid gap-3 @2xl/form:grid-cols-2">
                @foreach ($catalog->types($svc) as $kind)
                    <x-ui.option-card
                        layout="row"
                        :icon="$typeIcons[$kind] ?? 'document'"
                        :title="__('media_requests.types.'.$kind)"
                        :description="__('media_requests.type_hints.'.$key.'.'.$kind)"
                        :selected="$service === $svc && $type === $kind"
                        wire:click="pick('{{ $svc }}', '{{ $kind }}')"
                        data-test="pick-{{ $svc }}-{{ $kind }}"
                        wire:key="pick-{{ $svc }}-{{ $kind }}"
                    />
                @endforeach
            </div>
        </div>
    @endforeach
</div>
