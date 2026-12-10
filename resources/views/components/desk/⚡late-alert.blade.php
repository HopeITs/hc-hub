<?php

use App\Livewire\Concerns\Dashboard\ReadsDeskDecisions;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;

/**
 * The Desk's late strip, as hc-hr's "Past the deadline" line on its home:
 * how many decisions waiting on the viewer are late (the Needs you panel's
 * Late view, ReadsDeskDecisions) and a link to the first. Nothing is drawn
 * when nothing is late. Loaded deferred, so the Desk paints first.
 */
new class extends Component {
    use ReadsDeskDecisions;

    public function placeholder(): string
    {
        return '<div hidden></div>';
    }

    protected function visible(Builder $query, string $module): Builder
    {
        return $this->canView($module) ? $query : $query->whereRaw('1 = 0');
    }

    protected function canView(string $module): bool
    {
        return auth()->user()?->can("{$module}.view") === true;
    }

    protected function canViewFundingPosition(): bool
    {
        return $this->canView('funding-agreements') && $this->canView('transfers');
    }
};
?>

@php($late = $this->decisionsIn('late'))
<div>
    @if ($late->isNotEmpty())
        <div class="dk-late-alert" role="status" data-desk-late-alert="{{ $late->count() }}">
            <flux:icon.exclamation-triangle variant="outline" class="dk-late-alert-ic" />
            <span class="dk-late-alert-t">{{ trans_choice('desk.hello.late', $late->count(), ['count' => $late->count()]) }}</span>
            <a href="{{ $late->first()['href'] }}" wire:navigate class="dk-late-alert-a">{{ __('desk.hello.late_open') }}</a>
        </div>
    @endif
</div>
