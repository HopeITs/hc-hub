{{--
    The Monthly Matrix toolbar: group by proposal, center or indicator (all
    centers added up), the persons-with-disability switch, then the legend. Included by
    ⚡monthly-matrix.blade.php.
--}}
@php
    $groupOptions = [
        'proposal' => ['label' => __('reports.matrix.group_proposal'), 'test' => 'matrix-group-proposal'],
        'center' => ['label' => __('reports.matrix.view_rows'), 'test' => 'matrix-view-rows'],
        'indicator' => ['label' => __('reports.matrix.view_grouped'), 'test' => 'matrix-view-grouped'],
    ];
@endphp

<div class="mm-toolbar" data-matrix-toolbar>
    <div class="mm-toolbar-start">
        <span class="mm-toolbar-label" id="matrix-group-label">{{ __('reports.matrix.group_by') }}</span>
        <div class="dk-seg" role="group" aria-labelledby="matrix-group-label">
            @foreach ($groupOptions as $key => $option)
                <button type="button" wire:click="groupBy('{{ $key }}')" aria-pressed="{{ $this->resolvedGroup === $key ? 'true' : 'false' }}" data-test="{{ $option['test'] }}">{{ $option['label'] }}</button>
            @endforeach
        </div>

        <button type="button" class="mm-switch" wire:click="$toggle('pwd')" aria-pressed="{{ $pwd ? 'true' : 'false' }}" data-test="matrix-pwd">
            <span class="mm-switch-track" aria-hidden="true"><span></span></span>
            {{ __('reports.matrix.show_pwd') }}
        </button>

    </div>

    @include('tracking::pages.reports._monthly-matrix-legend')
</div>
