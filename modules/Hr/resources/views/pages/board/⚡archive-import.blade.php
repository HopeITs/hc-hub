<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Modules\Core\Models\User;
use Modules\Hr\Support\Board\BoardAccess;
use Modules\Hr\Support\Board\BoardArchiveImporter;
use Modules\Hr\Support\Board\BoardArchiveReader;

/*
 * Old minutes, from before the system: the secretary drops one or more
 * files, each is read on the server for its number, date and times, and
 * they confirm (or correct) them before it is saved as a meeting that was
 * held, with the signed file kept as it is. Drawn inside hr::board.index.
 */
new class extends Component {
    use WithFileUploads;

    public bool $open = false;

    /** @var array<int, TemporaryUploadedFile> */
    public array $files = [];

    /**
     * One row per file read, the fields as found (and as corrected).
     *
     * @var array<int, array{name: string, number: string, date: string, from: string, to: string, location: string, room: string, led_by: string, purpose: string}>
     */
    public array $rows = [];

    /**
     * What was read from each file (kept for search), by row.
     *
     * @var array<int, string>
     */
    #[Locked]
    public array $texts = [];

    public function mount(): void
    {
        abort_unless($this->allowed(), 403);
    }

    public function updatedFiles(): void
    {
        abort_unless($this->allowed(), 403);

        app(BoardArchiveImporter::class)->ensureOpen();

        $this->validate(['files' => ['required', 'array', 'max:20'], 'files.*' => ['file', 'mimes:pdf,docx,doc', 'max:20480']], [], [
            'files.*' => __('hr_board.archive.file'),
        ]);

        $reader = app(BoardArchiveReader::class);
        $this->rows = [];
        $this->texts = [];

        foreach ($this->files as $index => $file) {
            $found = $reader->read($file->getRealPath(), $file->getClientOriginalExtension(), $file->getClientOriginalName());

            $this->texts[$index] = $found['text'];
            $this->rows[$index] = [
                'name' => $file->getClientOriginalName(),
                'number' => $found['number'] !== null ? (string) $found['number'] : '',
                'date' => (string) $found['date'],
                'from' => (string) $found['from'],
                'to' => (string) $found['to'],
                'location' => (string) $found['location'],
                'room' => '',
                'led_by' => (string) $found['led_by'],
                'purpose' => '',
            ];
        }
    }

    /** Saves one row as a held meeting with its original file. */
    public function saveRow(int $index): void
    {
        abort_unless($this->allowed(), 403);

        if (! isset($this->rows[$index], $this->files[$index])) {
            return;
        }

        $this->validate([
            "rows.$index.number" => ['required', 'integer', 'min:1', 'max:99999'],
            "rows.$index.date" => ['required', 'date', 'before_or_equal:today'],
            "rows.$index.from" => ['nullable', 'date_format:H:i'],
            "rows.$index.to" => ['nullable', 'date_format:H:i'],
            "rows.$index.location" => ['nullable', 'string', 'max:255'],
            "rows.$index.room" => ['nullable', 'string', 'max:60'],
            "rows.$index.led_by" => ['nullable', 'string', 'max:255'],
            "rows.$index.purpose" => ['nullable', 'string', 'max:2000'],
        ], [], [
            "rows.$index.number" => __('hr_board.archive.number'),
            "rows.$index.date" => __('hr_board.archive.date'),
        ]);

        $row = $this->rows[$index];

        try {
            app(BoardArchiveImporter::class)->import($this->files[$index], [
                'number' => (int) $row['number'],
                'date' => $row['date'],
                'from' => $row['from'] !== '' ? $row['from'] : null,
                'to' => $row['to'] !== '' ? $row['to'] : null,
                'location' => $row['location'] !== '' ? $row['location'] : null,
                'room' => $row['room'] !== '' ? $row['room'] : null,
                'led_by' => $row['led_by'] !== '' ? $row['led_by'] : null,
                'purpose' => $row['purpose'] !== '' ? $row['purpose'] : null,
                'text' => $this->texts[$index] ?? null,
            ], $this->user());
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError($field === 'archive' ? $field : "rows.$index.$field", $messages[0]);
            }

            return;
        }

        unset($this->rows[$index], $this->files[$index], $this->texts[$index]);
        Flux::toast(variant: 'success', text: __('hr_board.archive.saved', ['number' => $row['number']]));
        $this->dispatch('board-archive-imported');

        if ($this->rows === []) {
            $this->reset(['files', 'rows', 'texts', 'open']);
        }
    }

    /** Saves every row that is ready; a row with a problem stays, with its message. */
    public function saveAll(): void
    {
        abort_unless($this->allowed(), 403);

        foreach (array_keys($this->rows) as $index) {
            try {
                $this->saveRow($index);
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $this->addError($field, $messages[0]);
                }
            }
        }
    }

    public function dropRow(int $index): void
    {
        abort_unless($this->allowed(), 403);

        unset($this->rows[$index], $this->files[$index], $this->texts[$index]);
    }

    /** @return array<string, mixed> */
    public function with(): array
    {
        return ['archiveOpen' => app(BoardArchiveImporter::class)->isOpen()];
    }

    /** The secretary keeps the minutes, old ones included. */
    private function allowed(): bool
    {
        $user = Auth::user();

        return $user instanceof User && app(BoardAccess::class)->canWrite($user);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
};
?>

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
@endphp

<div>
    @if (! $archiveOpen)
        <p class="text-sm {{ $muted }}" role="status">{{ __('hr_board.archive.closed') }}</p>
    @elseif (! $open)
        <x-ui.button size="sm" icon="inbox-arrow-down" wire:click="$set('open', true)" data-test="board-archive-open">{{ __('hr_board.archive.open') }}</x-ui.button>
    @else
        <x-ui.panel class="grid gap-4 p-4" data-testid="board-archive-import" aria-labelledby="board-archive-title">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 id="board-archive-title" class="font-semibold">{{ __('hr_board.archive.title') }}</h2>
                    <p class="mt-1 text-sm {{ $muted }}">{{ __('hr_board.archive.help') }}</p>
                </div>
                <x-ui.button tone="ghost" size="sm" wire:click="$set('open', false)">{{ __('hr_board.close') }}</x-ui.button>
            </div>

            <div>
                {{-- The native picker's own button does not follow the theme: a labelled button opens it instead. --}}
                <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-secondary-light bg-white px-3 py-1.5 text-sm font-medium hover:bg-secondary-soft focus-within:outline-2 focus-within:outline-offset-2 dark:border-line-strong dark:bg-surface-2 dark:hover:bg-surface-3">
                    <flux:icon name="inbox-arrow-down" class="size-4" />
                    {{ __('hr_board.archive.choose') }}
                    <input type="file" wire:model="files" multiple accept=".pdf,.docx,.doc" class="sr-only" aria-label="{{ __('hr_board.archive.file') }}" />
                </label>
                <span class="ms-2 text-sm {{ $muted }}">{{ __('hr_board.archive.types') }}</span>
                <p class="mt-1 text-sm {{ $muted }}" wire:loading wire:target="files">{{ __('hr_board.archive.reading') }}</p>
                @error('files')
                    <p class="mt-1 text-sm font-medium text-status-critical" role="alert">{{ $message }}</p>
                @enderror
                @error('files.*')
                    <p class="mt-1 text-sm font-medium text-status-critical" role="alert">{{ $message }}</p>
                @enderror
                @error('archive')
                    <p class="mt-1 text-sm font-medium text-status-critical" role="alert">{{ $message }}</p>
                @enderror
            </div>

            @if ($rows !== [])
                <p class="text-sm {{ $muted }}">{{ __('hr_board.archive.check') }}</p>

                @foreach ($rows as $index => $row)
                    <div class="grid gap-3 rounded-panel border border-panel-border p-4" wire:key="archive-row-{{ $index }}">
                        <p class="truncate font-semibold" title="{{ $row['name'] }}" dir="auto">{{ $row['name'] }}</p>
                        <div class="grid gap-3 @lg:grid-cols-4">
                            <x-ui.form-input type="number" min="1" :label="__('hr_board.archive.number')" required wire:model="rows.{{ $index }}.number" />
                            <x-ui.form-input type="date" :label="__('hr_board.archive.date')" required wire:model="rows.{{ $index }}.date" />
                            <x-ui.form-input type="time" :label="__('hr_board.archive.from')" wire:model="rows.{{ $index }}.from" />
                            <x-ui.form-input type="time" :label="__('hr_board.archive.to')" wire:model="rows.{{ $index }}.to" />
                            <x-ui.form-input class="@lg:col-span-2" :label="__('hr_board.fields.location')" wire:model="rows.{{ $index }}.location" />
                            <x-ui.form-input :label="__('hr_board.fields.room')" wire:model="rows.{{ $index }}.room" />
                            <x-ui.form-input :label="__('hr_board.fields.led-by')" wire:model="rows.{{ $index }}.led_by" />
                            <x-ui.form-input class="@lg:col-span-4" :label="__('hr_board.fields.purpose')" wire:model="rows.{{ $index }}.purpose" />
                        </div>
                        @if ($row['number'] === '' || $row['date'] === '')
                            <p class="text-sm {{ $muted }}">{{ __('hr_board.archive.not-found') }}</p>
                        @endif
                        <div class="flex flex-wrap gap-2">
                            <x-ui.button tone="primary" size="sm" wire:click="saveRow({{ $index }})">{{ __('hr_board.archive.save') }}</x-ui.button>
                            <x-ui.button tone="ghost" size="sm" wire:click="dropRow({{ $index }})">{{ __('hr_board.remove') }}</x-ui.button>
                        </div>
                    </div>
                @endforeach

                @if (count($rows) > 1)
                    <div>
                        <x-ui.button tone="primary" size="sm" wire:click="saveAll">{{ __('hr_board.archive.save-all') }}</x-ui.button>
                    </div>
                @endif
            @endif
        </x-ui.panel>
    @endif
</div>
