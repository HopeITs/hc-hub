{{--
    Component sheet (/_ui, local and testing only: UiSheetController).
    Every shared x-ui component in every state, in the same sections and order
    as hc-hr's sheet (resources/views/ui-sheet.blade.php there), so a screenshot
    of each can be compared section by section (UI unification phase 2).
    Static: nothing here reads data. Fields bind to names no component holds; the
    controller hands in one validation error so the invalid state shows.
--}}
@php
    use App\Enums\StatusTone;
    use Modules\Hr\Enums\EmployeeStatus;
    use Modules\Tracking\Enums\DonorReportState;
    use Modules\Tracking\Enums\ProposalStatus;
    use Modules\Tracking\Enums\ReopenRequestStatus;

    $section = 'rounded-surface border border-line bg-surface-1 p-5 shadow-e1';
    $h2 = 'mb-1 text-h4 font-extrabold text-ink';
@endphp
<x-layouts::app.sidebar title="Component sheet">
    <div class="mx-auto flex max-w-6xl flex-col gap-6 p-4 sm:p-6" data-testid="ui-sheet">
        <header>
            <h1 class="page-title">Component sheet</h1>
            <p class="mt-1 max-w-xl text-body text-ink-muted">Every shared component in every state. Check it in both themes and both directions.</p>
        </header>

        {{-- Status --}}
        <section class="{{ $section }}" data-ui-section="status">
            <h2 class="{{ $h2 }}">Status</h2>
            <p class="mb-4 text-small text-ink-muted">Icon, words and fill shape. Never colour.</p>
            <div class="flex flex-wrap items-center gap-2" data-testid="ui-tones">
                @foreach (StatusTone::cases() as $tone)
                    <x-ui.chip :tone="$tone">{{ $tone->name }}</x-ui.chip>
                @endforeach
            </div>
            <div class="mt-4 grid gap-3 sm:grid-cols-3">
                @foreach ([ProposalStatus::cases(), ReopenRequestStatus::cases(), DonorReportState::cases()] as $cases)
                    <div class="flex flex-wrap items-center gap-2">
                        @foreach ($cases as $case)
                            <x-ui.enum-badge :case="$case" />
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Tags --}}
        <section class="{{ $section }}" data-ui-section="tags">
            <h2 class="{{ $h2 }} mb-4">Tags</h2>
            <div class="flex flex-wrap items-center gap-2">
                @foreach (StatusTone::cases() as $tone)
                    <x-ui.tag :tone="$tone">{{ $tone->name }}</x-ui.tag>
                @endforeach
            </div>
        </section>

        {{-- Buttons --}}
        <section class="{{ $section }}" data-ui-section="buttons">
            <h2 class="{{ $h2 }} mb-4">Buttons</h2>
            <div class="flex flex-col gap-3">
                @foreach (['sm', 'md', 'lg'] as $size)
                    <div class="flex flex-wrap items-center gap-2">
                        <x-button :loading="false" variant="primary" :size="$size" icon="plus">Primary</x-button>
                        @foreach (['outline', 'quiet', 'ghost', 'ink', 'danger', 'link'] as $variant)
                            <x-button :loading="false" :variant="$variant" :size="$size">{{ ucfirst($variant) }}</x-button>
                        @endforeach
                    </div>
                @endforeach
                <div class="flex flex-wrap items-center gap-2">
                    <x-button :loading="false" variant="primary" disabled>Disabled</x-button>
                    <x-button :loading="false" variant="quiet" disabled>Disabled</x-button>
                    <x-button :loading="false" variant="primary" size="icon" icon="plus" label="Add"  />
                    <x-button :loading="false" variant="quiet" size="icon" icon="pencil-square" label="Edit"  />
                </div>
            </div>
        </section>

        {{-- Form fields --}}
        <section class="{{ $section }}" data-ui-section="forms">
            <h2 class="{{ $h2 }} mb-4">Form fields</h2>
            <div class="grid gap-x-5 gap-y-4 sm:grid-cols-2">
                <x-ui.form-input label="Full name" wire:model="sheet.name" placeholder="Full name" required help="As written on the national ID." />
                <x-ui.form-input label="Email" type="email" wire:model="sheet.email" value="name@" />
                <x-ui.form-input label="City" wire:model="sheet.city" value="Damascus" />
                <x-ui.form-input label="Disabled" wire:model="sheet.disabled" value="—" disabled />
                <x-ui.form-textarea label="Notes" wire:model="sheet.notes" class="sm:col-span-2" />
                <div class="flex flex-col gap-3">
                    <flux:checkbox label="Send me a copy" checked />
                    <x-ui.form-segmented label="Day length" wire:model="sheet.length" value="fixed"
                        :options="[['value' => 'fixed', 'label' => 'Fixed'], ['value' => 'flexible', 'label' => 'Flexible']]" />
                </div>
                <div class="flex flex-col gap-3">
                    <x-ui.option-card icon="calendar-days" title="Work on weekends" description="Saturdays count as working days." :selected="true" />
                    <x-ui.option-card icon="clock" title="Fixed hours" :selected="false" />
                </div>
            </div>
        </section>

        {{-- Table --}}
        <section class="{{ $section }}" data-ui-section="table">
            <h2 class="{{ $h2 }} mb-4">Table</h2>
            <x-ui.data-table>
                <x-slot:head>
                    <th>Name</th>
                    <th>City</th>
                    <th>Status</th>
                </x-slot:head>
                @foreach ([['Rania Haddad', 'Damascus', EmployeeStatus::Active], ['Fadi Khoury', 'Aleppo', EmployeeStatus::AwaitingContract], ['Maya Saleh', 'Homs', EmployeeStatus::Inactive]] as [$name, $city, $status])
                    <tr>
                        <x-ui.data-table.cell label="Name">{{ $name }}</x-ui.data-table.cell>
                        <x-ui.data-table.cell label="City">{{ $city }}</x-ui.data-table.cell>
                        <x-ui.data-table.cell label="Status"><x-hr::employees.status-badge :status="$status" /></x-ui.data-table.cell>
                    </tr>
                @endforeach
            </x-ui.data-table>
        </section>

        <div class="grid gap-6 sm:grid-cols-2">
            <div class="flex flex-col gap-6">
                {{-- Card --}}
                <div class="flex flex-col gap-4" data-ui-section="card">
                    <h2 class="{{ $h2 }}">Card</h2>
                    <x-ui.panel title="Leave balance">
                        <p class="p-5 text-body text-ink-muted">12 days left this year.</p>
                    </x-ui.panel>
                    <x-ui.panel title="Contracts" :count="2">
                        <x-ui.data-table>
                            <x-slot:head>
                                <th>Contract</th>
                                <th>Ends</th>
                            </x-slot:head>
                            <tr><x-ui.data-table.cell label="Contract">Full time</x-ui.data-table.cell><x-ui.data-table.cell label="Ends">2027-03-31</x-ui.data-table.cell></tr>
                            <tr><x-ui.data-table.cell label="Contract">Consultancy</x-ui.data-table.cell><x-ui.data-table.cell label="Ends">2026-12-31</x-ui.data-table.cell></tr>
                        </x-ui.data-table>
                    </x-ui.panel>
                </div>
            </div>

            {{-- Dialogs: opened by name, so nothing here needs Livewire. --}}
            <div class="flex flex-col gap-4" x-data data-ui-section="dialogs">
                <h2 class="{{ $h2 }}">Dialogs</h2>
                <div class="flex flex-wrap gap-2">
                    <x-button :loading="false" variant="outline" x-on:click="Flux.modal('ui-confirm').show()" data-ui-open="confirm">Open the confirmation</x-button>
                    <x-button :loading="false" variant="quiet" x-on:click="Flux.modal('ui-form').show()" data-ui-open="form">Open the form</x-button>
                </div>
                <x-ui.confirm-modal name="ui-confirm" title="Delete this request?" message="It leaves every list, and the people on it are told." confirm="noop" confirm-label="Delete" />
                <x-ui.modal name="ui-form" title="New request" description="The team sees it once you send it.">
                    <x-ui.form-input label="Title" wire:model="sheet.title" />
                    <x-slot:actions>
                        <x-button :loading="false" variant="primary" type="button">Send</x-button>
                    </x-slot:actions>
                </x-ui.modal>
            </div>

            {{-- Empty state --}}
            <div data-ui-section="empty">
                <h2 class="{{ $h2 }} mb-3">Empty state</h2>
                <x-ui.empty-state icon="users" heading="No requests yet" body="Requests you send appear here.">
                    <x-slot:action>
                        <x-button :loading="false" variant="primary" size="icon" icon="plus" label="Add"  />
                    </x-slot:action>
                </x-ui.empty-state>
                <h2 class="{{ $h2 }} mb-3 mt-6">Empty state in a panel</h2>
                <x-ui.panel title="Requests">
                    <x-ui.empty-state icon="inbox" heading="Nothing here yet" body="New requests appear here." />
                </x-ui.panel>
            </div>
        </div>
    </div>
</x-layouts::app.sidebar>
