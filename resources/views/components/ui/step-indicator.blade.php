@props(['label', 'steps'])

{{-- Numbered wizard step strip (done = ink + check, current = brand, todo = outline). Only done steps are clickable. --}}
<ol class="step-indicator" aria-label="{{ $label }}" {{ $attributes }}>
    @foreach ($steps as $step)
        @php
            $state = $step['state'];
        @endphp
        <li class="step-indicator-item" data-state="{{ $state }}">
            <button type="button" class="step-indicator-button"
                @if (! empty($step['action'])) wire:click="{{ $step['action'] }}" @endif
                @disabled($state !== 'done')
                @if ($state === 'current') aria-current="step" @endif
                @if (! empty($step['test'])) data-test="{{ $step['test'] }}" @endif>
                <span class="step-indicator-num">
                    @if ($state === 'done')
                        <flux:icon.check variant="micro" aria-hidden="true" />
                        <span class="sr-only">{{ $step['number'] }}</span>
                    @else
                        {{ $step['number'] }}
                    @endif
                </span>
                <span class="step-indicator-label">{{ $step['label'] }}</span>
            </button>
        </li>
    @endforeach
</ol>
