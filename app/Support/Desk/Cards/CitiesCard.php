<?php

declare(strict_types=1);

namespace App\Support\Desk\Cards;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Core\Models\City;
use Modules\Core\Models\User;
use Modules\Hr\Support\Settings\HrAccess;
use Modules\Tracking\Models\ProposalLocation;

/**
 * Cities in card form: where the work happens, busiest city first.
 *
 * The Cities page also opens to HR (project-basics.view, hub-nav D19); a
 * user without cities.view sees only the governorates HR's own scope gives
 * them (regional HR its own), as HR's cities list did.
 */
final class CitiesCard extends PageCard
{
    public function route(): string
    {
        return 'admin.cities.index';
    }

    public function figures(User $user): array
    {
        $centers = $this->centersByCity($user);

        return [
            $this->figure(__('desk-workspace.card.figure.active_cities'), $this->cities($user)->where('is_active', true)->count(), 'good'),
            $this->figure(__('desk-workspace.card.figure.cities_with_work'), $centers->filter()->count()),
            $this->figure(__('desk-workspace.card.figure.centers'), $centers->sum()),
        ];
    }

    public function hero(User $user): array
    {
        $centers = $this->centersByCity($user);
        $top = collect($centers)->filter()->sortDesc()->take(3);
        $names = City::query()->whereIn('id', $top->keys())->get(['id', 'name_en', 'name_ar'])->keyBy('id');
        $most = max(1, (int) $top->max());

        return [
            'kind' => 'podium',
            'big' => $this->number((int) collect($centers)->filter()->count()),
            'caption' => (string) __('desk-workspace.card.figure.cities_with_work'),
            'tone' => 'active',
            'items' => array_values($top->map(fn (int|string $count, int|string $id): array => [
                'label' => (string) ($names[$id]->name ?? '—'),
                'value' => $this->number((int) $count),
                'share' => $this->share((int) $count, $most),
                'tone' => 'active',
            ])->values()->all()),
        ];
    }

    public function layout(): string
    {
        return 'rank';
    }

    protected function records(User $user, string $search): Collection
    {
        $centers = $this->centersByCity($user);
        $most = (int) (collect($centers)->max() ?? 0);
        $place = 0;

        return $this->cities($user)->select(['id', 'name_en', 'name_ar', 'is_active'])->orderBy(City::nameColumn())->get()
            ->sortByDesc(fn (City $city): int => (int) ($centers[$city->id] ?? 0))
            ->map(function (City $city) use ($centers, $most, &$place): array {
                $count = (int) ($centers[$city->id] ?? 0);
                $place++;

                return $this->shaped(
                    $this->row(
                        'ct-'.$city->id,
                        (string) $city->name,
                        trans_choice('desk-workspace.card.centers', $count, ['count' => $count]),
                        $city->is_active ? null : $this->activeBadge(false),
                        route($this->route()),
                        $city->name_en.' '.$city->name_ar,
                    ),
                    lead: ['kind' => 'rank', 'big' => (string) $place, 'tone' => $place <= 3 && $count > 0 ? 'active' : 'neutral'],
                    end: ['big' => $this->number($count)],
                    bar: ['to' => $this->share($count, $most), 'tone' => 'active'],
                );
            })->values();
    }

    /**
     * The places in each city (Y-16, D-93), which is what the directory
     * counts when it is filtered by that city.
     *
     * @return Collection<int, int> city id => places there
     */
    private function centersByCity(User $user): Collection
    {
        $cityIds = $user->can('cities.view') ? null : HrAccess::for($user)->cityIds();

        return ProposalLocation::query()->toBase()->whereNotNull('city_id')
            ->when($cityIds !== null, fn ($query) => $query->whereIn('city_id', $cityIds))
            ->selectRaw('city_id, count(*) as total')->groupBy('city_id')->pluck('total', 'city_id')
            ->map(fn (mixed $total): int => (int) $total);
    }

    /**
     * The governorates this user may see on the card.
     *
     * @return Builder<City>
     */
    private function cities(User $user): Builder
    {
        return $user->can('cities.view') ? City::query() : HrAccess::for($user)->scopeToCities(City::query(), 'id');
    }
}
