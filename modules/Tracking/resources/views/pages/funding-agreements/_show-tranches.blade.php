        {{-- Every tranche, with every figure of its journey in its own column. --}}
        {{-- Export and the ledger link live in the header's More menu. --}}
        <section class="min-w-0" aria-labelledby="tranches-heading" data-tranches>
            <h2 id="tranches-heading" class="text-xl font-bold tracking-tight {{ $inkText }}">
                {{ __('funding_agreements.tranches') }}
                <span class="ms-1 text-base font-semibold tabular-nums {{ $mutedText }}">{{ count($journeys) }}</span>
            </h2>
            <x-tracking::proposals.partner-note :partner="$proposal->mainPartner" for="transfers" class="mt-1 block text-sm" />

            @if ($journeys === [])
                <div class="mt-6">
                    <x-center-empty-state class="rtl:[&_svg]:-scale-x-100" icon="arrow-right-circle" :title="__('funding_agreements.no_tranches_scheduled')" :description="__('funding_agreements.payments_scheduled_under_this_agreement_will_appear_here')" />
                </div>
            @else
                <x-tracking::funding.tranche-table class="mt-4" :transfers="$this->transfers" :caption="__('funding_agreements.tranches_of_name', ['name' => \App\Support\Bidi::isolate($donor->name.' · '.$proposal->name)])" editable />
            @endif

            @if ($money['unscheduled'] > 0.0)
                <div class="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 py-4" data-unscheduled-line>
                    <p class="flex items-center gap-2 text-sm {{ $mutedText }}">
                        <span class="size-2 rounded-full border-2 border-dashed border-secondary-light" aria-hidden="true"></span>
                        {{ __('funding_agreements.not_scheduled_yet') }}
                        <span class="font-bold tabular-nums {{ $inkText }}">{{ $amount($money['unscheduled']) }} {{ $currency }}</span>
                    </p>
                    @can('transfers.create')
                    <x-button variant="ghost" size="sm" icon="calendar-days" wire:click="openTransferCreate({{ $agreement->id }})" data-test="schedule-the-rest">{{ __('funding_agreements.schedule_the_rest') }}</x-button>
                    @endcan
                </div>
            @endif
        </section>
