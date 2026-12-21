{{--
    The handover / clearance form (نموذج تسليم وإخلاء طرف), A4, printed from
    the browser in the reader's language: the employee, what they hold now,
    what they returned, and two signature lines. It carries the rows the
    viewer reads in the profile tab and never a price, invoice or supplier.
    Rendered by EmployeeCustodyFormController with $employee, $current
    (assets held now) and $returned (closed custodies).
--}}
@php
    $l = fn (string $key, array $replace = []): string => (string) __('inventory.custody_form.'.$key, $replace);
    $date = fn (?\DateTimeInterface $value): string => $value === null ? '—' : \Illuminate\Support\Carbon::instance($value)->translatedFormat(__('formats.date'));
    $item = fn (?\Modules\Inventory\Models\Asset $asset): string => $asset === null ? '—' : collect([$asset->category?->name, trim(($asset->brand ?? '').' '.($asset->model ?? ''))])->filter(fn (?string $part): bool => $part !== null && $part !== '')->implode(' · ');
    $cell = 'border border-secondary-light px-3 py-2 align-top';
    $head = 'border border-secondary-light bg-secondary-soft/40 px-3 py-2 text-start align-top font-semibold';
@endphp

<x-layouts::print :title="$l('title').' – '.$employee->name">
    <div class="mb-8 flex flex-wrap items-start justify-between gap-4 print:hidden">
        <p class="text-sm text-secondary-medium">{{ $l('hint') }}</p>
        <x-button icon="printer" :reveal="false" :loading="false" onclick="window.print()" data-test="print-custody-form">{{ $l('print') }}</x-button>
    </div>

    <article class="mx-auto max-w-3xl leading-relaxed" data-test="custody-form">
        <h1 class="mb-6 text-center text-2xl font-bold">{{ $l('title') }}</h1>

        <dl class="mb-6 grid grid-cols-1 gap-x-8 gap-y-2 text-sm sm:grid-cols-2">
            <div class="flex gap-2"><dt class="font-semibold">{{ $l('employee') }}:</dt><dd dir="auto">{{ $employee->name }}</dd></div>
            <div class="flex gap-2"><dt class="font-semibold">{{ $l('printed_on') }}:</dt><dd><bdi>{{ now()->translatedFormat(__('formats.date')) }}</bdi></dd></div>
            @if ($employee->city !== null)
                <div class="flex gap-2"><dt class="font-semibold">{{ $l('city') }}:</dt><dd dir="auto">{{ $employee->city->name }}</dd></div>
            @endif
        </dl>

        <h2 class="mb-2 text-lg font-bold">{{ $l('current') }}</h2>

        @if ($current->isEmpty())
            <p class="mb-6 border border-secondary-light px-3 py-3 text-sm" data-test="custody-form-empty">{{ $l('holds_nothing') }}</p>
        @else
            <div class="mb-6 overflow-x-auto print:overflow-visible">
            <table class="w-full border-collapse text-sm" data-test="custody-form-current">
                <thead>
                    <tr>
                        <th class="{{ $head }}">{{ $l('columns.tag') }}</th>
                        <th class="{{ $head }}">{{ $l('columns.item') }}</th>
                        <th class="{{ $head }}">{{ $l('columns.serial') }}</th>
                        <th class="{{ $head }}">{{ $l('columns.condition_out') }}</th>
                        <th class="{{ $head }}">{{ $l('columns.handed_at') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($current as $asset)
                        <tr>
                            <td class="{{ $cell }}"><bdi class="whitespace-nowrap font-mono">{{ $asset->asset_tag }}</bdi></td>
                            <td class="{{ $cell }}" dir="auto">{{ $item($asset) }}</td>
                            <td class="{{ $cell }}"><bdi class="font-mono">{{ $asset->serial_number ?? '—' }}</bdi></td>
                            <td class="{{ $cell }}">{{ $asset->openCustody?->condition_out->label() ?? '—' }}</td>
                            <td class="{{ $cell }}"><bdi>{{ $date($asset->openCustody?->handed_at) }}</bdi></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif

        @if ($returned->isNotEmpty())
            <h2 class="mb-2 text-lg font-bold">{{ $l('returned') }}</h2>
            <div class="mb-6 overflow-x-auto print:overflow-visible">
            <table class="w-full border-collapse text-sm" data-test="custody-form-returned">
                <thead>
                    <tr>
                        <th class="{{ $head }}">{{ $l('columns.tag') }}</th>
                        <th class="{{ $head }}">{{ $l('columns.item') }}</th>
                        <th class="{{ $head }}">{{ $l('columns.serial') }}</th>
                        <th class="{{ $head }}">{{ $l('columns.condition_in') }}</th>
                        <th class="{{ $head }}">{{ $l('columns.returned_at') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($returned as $custody)
                        <tr>
                            <td class="{{ $cell }}"><bdi class="whitespace-nowrap font-mono">{{ $custody->asset?->asset_tag ?? '—' }}</bdi></td>
                            <td class="{{ $cell }}" dir="auto">{{ $item($custody->asset) }}</td>
                            <td class="{{ $cell }}"><bdi class="font-mono">{{ $custody->asset?->serial_number ?? '—' }}</bdi></td>
                            <td class="{{ $cell }}">{{ $custody->condition_in?->label() ?? '—' }}</td>
                            <td class="{{ $cell }}"><bdi>{{ $date($custody->returned_at) }}</bdi></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif

        @if ($current->isNotEmpty())
            <p class="mt-6 text-sm">{{ $l('statement') }}</p>
        @endif

        <div class="mt-16 grid grid-cols-2 gap-10 text-center text-sm">
            <div class="border-t border-secondary-dark pt-2" data-test="custody-form-signature-employee">{{ $l('signature_employee') }}</div>
            <div class="border-t border-secondary-dark pt-2" data-test="custody-form-signature-officer">{{ $l('signature_officer') }}</div>
        </div>
    </article>
</x-layouts::print>
