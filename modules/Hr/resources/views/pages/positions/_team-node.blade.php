{{--
    One position in the team chart: the photo cards of the people holding it, a
    card per open seat, and beneath it a toggle that opens its direct reports.
    Reads $chart, $positions, $nodeId, $depth, $openOnly, $canRequestHire; includes itself per child.
--}}
@php
    $node = $positions->get($nodeId);
    $kids = array_values(array_filter($chart['children'][$nodeId] ?? [], fn (int $id): bool => $positions->has($id)));
    $people = $chart['holders'][$nodeId] ?? [];
    $open = max(0, (int) $node?->max_emp - (int) $node?->exist_emp);
    $shownVacant = min($open, 3);
    $programName = $node === null ? '' : \Modules\Core\Models\Program::nameOf($node->program_id);
    $cityName = $node === null ? '' : \Modules\Core\Models\City::nameOf($node->city_id);
@endphp

@if ($node !== null && $depth < 25)
    <li role="treeitem" class="tc-node" wire:key="team-{{ $nodeId }}" data-team-position="{{ $nodeId }}" @if ($isTop ?? false) data-tc-top @endif
        x-data="{ open: {{ $kids !== [] && ($depth < 1 || $openOnly) ? 'true' : 'false' }} }"
        x-on:team-chart-expand.window="open = true"
        x-on:team-chart-collapse.window="open = false"
        @if ($kids !== []) x-bind:aria-expanded="open.toString()" @endif>
        <div class="tc-box">
            <div class="tc-people">
                @foreach ($people as $person)
                    @php
                        $tag = $person['username'] ? 'a' : 'div';
                    @endphp
                    {{-- Message this person straight from the chart (hc-hr org-chart chat button). Outside the card's link: a button cannot sit in an anchor. --}}
                    <div class="tc-card-wrap">
                    <{{ $tag }} class="tc-card" @if ($person['username']) href="{{ route('hr.employees.show', $person['username']) }}" wire:navigate aria-label="{{ $person['name'] }}" data-open-profile="{{ $person['id'] }}" @endif data-team-person>
                        <div class="tc-photo"><img src="{{ $person['avatar'] }}" alt="" loading="lazy" draggable="false"></div>
                        <div class="tc-info">
                            <span class="tc-name" dir="auto">{{ $person['first'] }}</span>
                            <span class="tc-name" dir="auto">{{ $person['last'] }}</span>
                            <span class="tc-title" dir="auto">{{ $node->title }}</span>
                            @if ($programName !== '')
                                <span class="tc-meta">{{ $programName }}</span>
                            @endif
                            @if ($cityName !== '')
                                <span class="tc-meta font-semibold">{{ $cityName }}</span>
                            @endif
                        </div>
                    </{{ $tag }}>
                    @if ($person['id'])
                        <x-hr::chat.message-button :employee-id="$person['id']" :name="$person['name']" variant="icon" class="tc-chat" />
                    @endif
                    </div>
                @endforeach

                @for ($seat = 0; $seat < $shownVacant; $seat++)
                    <div class="tc-card tc-card--vacant" data-open-seats>
                        <div class="tc-photo"><span class="tc-photo-empty"><flux:icon.user class="size-1/2" /></span></div>
                        <div class="tc-info">
                            <span class="tc-name">{{ __('hr_positions.team.vacant') }}</span>
                            <span class="tc-title" dir="auto">{{ $node->title }}</span>
                            @if ($programName !== '')
                                <span class="tc-meta">{{ $programName }}</span>
                            @endif
                            @if ($cityName !== '')
                                <span class="tc-meta font-semibold">{{ $cityName }}</span>
                            @endif
                            @if ($canRequestHire ?? false)
                                <a href="{{ route('hr.recruitment.requests.create', ['type' => \Modules\Hr\Enums\RecruitmentRequestType::FillVacancy->value, 'position_id' => $nodeId]) }}" wire:navigate class="tc-hire" data-request-hire="{{ $nodeId }}">{{ __('hr_positions.team.request_hire') }}</a>
                            @endif
                        </div>
                    </div>
                @endfor

                @if ($people === [] && $open === 0)
                    {{-- Nobody holds it, yet its seat count says full: drawn as an empty seat, as hc-hr does. --}}
                    <div class="tc-card tc-card--vacant">
                        <div class="tc-photo"><span class="tc-photo-empty"><flux:icon.user class="size-1/2" /></span></div>
                        <div class="tc-info">
                            <span class="tc-name">{{ __('hr_positions.team.vacant') }}</span>
                            <span class="tc-title" dir="auto">{{ $node->title }}</span>
                            @if ($programName !== '')
                                <span class="tc-meta">{{ $programName }}</span>
                            @endif
                        </div>
                    </div>
                @endif
            </div>

            @if ($open > $shownVacant)
                <p class="mt-1 text-center text-xs font-semibold text-status-warn">{{ trans_choice('hr_positions.team.open_count', $open, ['count' => $open]) }}</p>
            @endif

            @if ($kids !== [])
                <button type="button" class="tc-toggle" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" x-bind:title="open ? @js(__('hr_positions.team.collapse')) : @js(__('hr_positions.team.expand'))">
                    <span>{{ trans_choice('hr_positions.team.reports', count($kids), ['count' => count($kids)]) }}</span>
                    <flux:icon.chevron-down class="size-4 shrink-0 transition-transform" x-bind:class="open ? 'rotate-180' : ''" />
                </button>
            @endif
        </div>

        @if ($kids !== [])
            <ul class="tc-children" role="group" x-show="open" x-cloak>
                @foreach ($kids as $childId)
                    @include('hr::pages.positions._team-node', ['nodeId' => $childId, 'depth' => $depth + 1, 'isTop' => false])
                @endforeach
            </ul>
        @endif
    </li>
@endif
