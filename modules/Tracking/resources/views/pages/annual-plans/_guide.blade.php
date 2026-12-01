{{-- "How this works for you": the steps of the person reading the page, collapsed by default ($guideKey: pm, meal, officer, centre, ceo, viewer). --}}
<details class="rounded-panel border border-panel-border bg-paper px-4 py-3" data-guide="{{ $guideKey }}">
    <summary class="cursor-pointer text-sm font-bold">{{ __('annual_plans.wf.guide_title') }}</summary>
    <ol class="mt-2.5 flex list-decimal flex-col gap-1 ps-5 text-sm text-desk-ink-2">
        @foreach (__('annual_plans.wf.guide.'.$guideKey) as $line)
            <li>{!! $line !!}</li>
        @endforeach
    </ol>
</details>
