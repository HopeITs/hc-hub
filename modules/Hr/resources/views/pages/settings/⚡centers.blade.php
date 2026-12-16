<?php

use App\Support\XlsxExport;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Modules\Core\Models\Center;
use Modules\Core\Models\City;
use Modules\Hr\Models\Position;
use Modules\Hr\Support\Settings\HrAccess;
use Modules\Hr\Support\Settings\OrgCounts;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * HR's facts on the centers: a read-only list with each center's
 * governorate, working hours, positions and current headcount, and its
 * export. A regional HR role sees its own governorates' centers only.
 * Centers are Core rows created from a Tracking proposal: nothing is added
 * or edited here. Not a page of its own any more: it is HR's part of the
 * one Centers page (tracking::centers.index, hub-nav D20), mounted there
 * for centers.view holders; /hr/centers redirects to that page.
 */
new class extends Component {
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $city = '';

    #[Url(except: '')]
    public string $status = '';

    public function mount(): void
    {
        Gate::authorize('centers.view');

        $this->normalise();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'city', 'status'], true)) {
            $this->normalise();
            $this->resetPage();
        }
    }

    private function normalise(): void
    {
        if (! in_array($this->status, ['active', 'inactive'], true)) {
            $this->status = '';
        }

        if ($this->city !== '' && ! array_key_exists((int) $this->city, $this->cityOptions)) {
            $this->city = '';
        }
    }

    /** @return list<int>|null */
    private function cityIds(): ?array
    {
        return HrAccess::for(Auth::user())->cityIds();
    }

    /**
     * The governorates the viewer may filter by: id => name.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function cityOptions(): array
    {
        $allowed = $this->cityIds();
        $options = City::options(withNational: false);

        return $allowed === null ? $options : array_intersect_key($options, array_flip($allowed));
    }

    /** @return LengthAwarePaginator<int, Center> */
    #[Computed]
    public function centers(): LengthAwarePaginator
    {
        return $this->centersQuery()->paginate(25);
    }

    /** The centers behind the filters, every page of them, as an .xlsx workbook. */
    public function exportXlsx(): StreamedResponse
    {
        Gate::authorize('centers.export');

        $employeeCounts = $this->employeeCounts;

        return XlsxExport::download(
            'centers_'.now()->format('Y-m-d').'.xlsx',
            [
                __('hr_employees.fields.id'), __('hr_settings.fields.name_ar'), __('hr_settings.fields.name_en'), __('common.city'),
                __('hr_settings.centers.hours'), __('hr_settings.centers.address'), __('hr_settings.cities.positions'),
                __('hr_settings.cities.employees'), __('common.status'),
            ],
            $this->centersQuery()->lazy(200)->map(fn (Center $center): array => [
                $center->id,
                $center->name_ar,
                $center->name_en,
                City::nameOf($center->city_id),
                OrgCounts::hours($center->open_at, $center->close_at),
                trim((string) ($center->address_en ?: $center->address_ar)),
                (int) $center->positions_count,
                (int) $employeeCounts->get($center->id, 0),
                __($center->is_active ? 'common.active' : 'hr_settings.inactive'),
            ]),
            sheetName: __('hr_settings.titles.centers'),
        );
    }

    /** @return Builder<Center> */
    private function centersQuery(): Builder
    {
        return HrAccess::for(Auth::user())
            ->scopeToCities(Center::query())
            ->select(['id', 'name_en', 'name_ar', 'city_id', 'open_at', 'close_at', 'address_en', 'address_ar', 'is_active'])
            ->search($this->search)
            ->when($this->city !== '', fn ($query) => $query->where('city_id', (int) $this->city))
            ->when($this->status !== '', fn ($query) => $query->where('is_active', $this->status === 'active'))
            ->withCount('positions')
            // Positions without a center in its governorate whose program it
            // serves (Position::servingCenter): shared with that program's
            // other centers there, so they are counted apart.
            ->addSelect(['shared_positions_count' => Position::query()
                ->selectRaw('count(*)')
                ->whereNull('positions.center_id')
                ->whereColumn('positions.city_id', 'centers.city_id')
                ->whereExists(fn ($links) => $links
                    ->selectRaw('1')
                    ->from('center_program')
                    ->whereColumn('center_program.center_id', 'centers.id')
                    ->whereColumn('center_program.program_id', 'positions.program_id')),
            ])
            ->orderByDesc('is_active')
            ->orderBy(Center::nameColumn())
            ->orderBy('id');
    }

    /** @return Collection<int, int> */
    #[Computed]
    public function employeeCounts(): Collection
    {
        return OrgCounts::employees('center_id', $this->cityIds());
    }
};
?>

@php
    $centers = $this->centers;
    $employeeCounts = $this->employeeCounts;
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $badge = 'inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-xs font-semibold whitespace-nowrap';
    $arabic = app()->getLocale() === 'ar';
@endphp

<div id="hr-centers-heading" data-hr-centers>
    <div class="mb-3 flex flex-wrap items-center gap-2">
        <x-desk.register-search class="min-w-0 flex-1" :label="__('hr_settings.centers.search')" wire:model.live.debounce.300ms="search" />

        @if (count($this->cityOptions) > 1)
            <x-ui.header-filter-select :label="__('common.city')" wire:model.live="city" :value="$city">
                <option value="">{{ __('hr_settings.centers.all_cities') }}</option>
                @foreach ($this->cityOptions as $cityId => $cityName)
                    <option value="{{ $cityId }}">{{ $cityName }}</option>
                @endforeach
            </x-ui.header-filter-select>
        @endif
        <x-ui.header-filter-select :label="__('common.status')" wire:model.live="status" :value="$status">
            <option value="">{{ __('common.all_statuses') }}</option>
            <option value="active">{{ __('common.active') }}</option>
            <option value="inactive">{{ __('hr_settings.inactive') }}</option>
        </x-ui.header-filter-select>

        <span class="text-xs font-semibold tabular-nums {{ $muted }}" data-count-badge>{{ trans_choice('hr_settings.count_rows', $centers->total(), ['count' => $centers->total()]) }}</span>

        @can('centers.export')
            <span class="ms-auto flex flex-wrap items-center gap-2">
                <x-button variant="outline" icon="arrow-down-tray" wire:click="exportXlsx" target="exportXlsx" data-test="export-centers">{{ __('common.export_excel') }}</x-button>
            </span>
        @endcan
    </div>

    <p class="mb-3 type-meta {{ $muted }}" data-test="hr-centers-read-only">{{ __('hr_settings.centers.read_only_note') }}</p>

    @if ($centers->isEmpty())
        <x-center-empty-state icon="building-office-2" :title="__('hr_settings.no_matches')" :description="__('common.change_the_search_or_filters_and_try_again')" />
    @else
        <x-ui.data-table :caption="__('hr_settings.titles.centers')">
            <x-slot:head>
                <th>{{ __('hr_settings.centers.center') }}</th>
                <th class="w-36">{{ __('common.city') }}</th>
                <th class="w-36">{{ __('hr_settings.centers.hours') }}</th>
                <th>{{ __('hr_settings.centers.address') }}</th>
                <th class="w-24">{{ __('hr_settings.cities.positions') }}</th>
                <th class="w-24">{{ __('hr_settings.cities.employees') }}</th>
                <th class="w-28">{{ __('common.status') }}</th>
                <th class="w-14"><span class="sr-only">{{ __('common.actions') }}</span></th>
            </x-slot:head>

            @foreach ($centers as $center)
                @php
                    $address = trim((string) ($arabic ? ($center->address_ar ?: $center->address_en) : ($center->address_en ?: $center->address_ar)));
                    $hours = OrgCounts::hours($center->open_at, $center->close_at);
                @endphp
                <tr wire:key="center-{{ $center->id }}" data-center-row="{{ $center->id }}" @class(['opacity-70' => ! $center->is_active])>
                    <x-ui.data-table.cell :label="__('hr_settings.centers.center')">
                        <bdi class="font-semibold">{{ $center->name }}</bdi>
                        @if ($center->secondary_name !== '' && $center->secondary_name !== $center->name)
                            <span class="block text-xs {{ $muted }}" dir="auto">{{ $center->secondary_name }}</span>
                        @endif
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('common.city')"><bdi>{{ City::nameOf($center->city_id) }}</bdi></x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('hr_settings.centers.hours')">
                        @if ($hours !== '')
                            <bdi dir="ltr" class="tabular-nums">{{ $hours }}</bdi>
                        @else
                            <span class="{{ $muted }}">—</span>
                        @endif
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('hr_settings.centers.address')">
                        @if ($address !== '')
                            <span dir="auto">{{ $address }}</span>
                        @else
                            <span class="{{ $muted }}">—</span>
                        @endif
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('hr_settings.cities.positions')" numeric>
                        <span data-center-positions="{{ $center->id }}">{{ $center->positions_count }}</span>
                        @if ((int) $center->shared_positions_count > 0)
                            <span class="block text-xs {{ $muted }}" data-test="center-shared-positions">{{ trans_choice('hr_settings.centers.shared_positions', (int) $center->shared_positions_count, ['count' => (int) $center->shared_positions_count]) }}</span>
                        @endif
                    </x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('hr_settings.cities.employees')" numeric><span data-center-headcount="{{ $center->id }}">{{ $employeeCounts->get($center->id, 0) }}</span></x-ui.data-table.cell>
                    <x-ui.data-table.cell :label="__('common.status')">
                        @if ($center->is_active)
                            <span class="{{ $badge }} border-status-good/30 bg-status-good-soft text-status-good">{{ __('common.active') }}</span>
                        @else
                            <span class="{{ $badge }} border-secondary-light text-secondary-dark dark:border-line-strong dark:text-ink">{{ __('hr_settings.inactive') }}</span>
                        @endif
                    </x-ui.data-table.cell>
                    <td class="px-3.5 py-2.5">
                        <span class="flex items-center justify-end">
                            <x-button variant="ghost" size="icon" icon="eye" :href="route('hr.settings.centers.show', $center->id)" wire:navigate :aria-label="__('common.view_name', ['name' => $center->name])"  />
                        </span>
                    </td>
                </tr>
            @endforeach
        </x-ui.data-table>

        @if ($centers->hasPages())
            <div class="mt-4">
                <flux:pagination :paginator="$centers" class="text-secondary-medium! dark:text-ink-muted!" scroll-to="#hr-centers-heading" />
            </div>
        @endif
    @endif
</div>
