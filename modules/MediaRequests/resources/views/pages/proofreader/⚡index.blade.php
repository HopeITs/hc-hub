<?php

use App\Rules\SecureUpload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\MediaRequests\Models\MediaProofread;
use Modules\MediaRequests\Models\MediaRequest;
use Modules\MediaRequests\Support\Assistant\Proofreader;
use Modules\MediaRequests\Support\Assistant\WordText;

/*
 * The proofreader as a page: paste a text or upload a Word file, check it,
 * see what changed, copy it or download it as Word. Every check that ran is
 * kept for the person who asked (newest first, up to MediaProofread::KEEP);
 * list, open, delete and download only ever reach the signed-in person's own
 * rows. Checks go through the same Proofreader as the in-field check: its
 * length, daily limit and "not set up" rules apply unchanged. Route gate:
 * media-requests.view-own.
 */
new #[Layout('layouts::desk'), Title('media_requests_proofreader.title')] class extends Component {
    use WithFileUploads;

    #[Url(as: 'tab', except: 'check')]
    public string $tab = 'check';

    public string $text = '';

    public $file = null;

    /** Where the text came from: "text" or the Word file's name. */
    #[Locked]
    public string $source = 'text';

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $result = null;

    /** The saved check on screen, for downloading it. */
    #[Locked]
    public ?int $savedId = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', MediaRequest::class);

        if (! in_array($this->tab, ['check', 'history'], true)) {
            $this->tab = 'check';
        }
    }

    /**
     * A Word file was chosen: read its text into the box.
     */
    public function updatedFile(WordText $word): void
    {
        Gate::authorize('viewAny', MediaRequest::class);

        $this->validate(['file' => $this->fileRules()], [], ['file' => __('media_requests_proofreader.file')]);

        $name = $this->file->getClientOriginalName();
        $text = $word->read($this->file->getRealPath());
        $this->file = null;

        if ($text === null || trim($text) === '') {
            $this->addError('file', __('media_requests_proofreader.file_empty'));

            return;
        }

        $this->text = $text;
        $this->source = mb_substr($name, 0, 190);
        $this->reset(['result', 'savedId']);

        if (mb_strlen($text) >= Proofreader::MaxChars) {
            $this->addError('file', __('media_requests_proofreader.file_long', ['n' => number_format(Proofreader::MaxChars)]));
        }
    }

    public function check(Proofreader $proofreader): void
    {
        Gate::authorize('viewAny', MediaRequest::class);

        $this->validate(['text' => ['required', 'string', 'max:'.Proofreader::MaxChars]], [], ['text' => __('media_requests_proofreader.text')]);

        $this->result = $proofreader->check($this->text, auth()->user());
        $this->savedId = null;

        if ($this->result['error'] !== null || auth()->user()->employee_id === null) {
            return;
        }

        $saved = MediaProofread::query()->create([
            'employee_id' => auth()->user()->employee_id,
            'source' => $this->source,
            'original' => $this->result['original'],
            'corrected' => $this->result['corrected'],
            'result' => collect($this->result)->except(['original', 'corrected'])->all(),
        ]);
        $this->savedId = $saved->id;

        $old = $this->mine()->latest('id')->skip(MediaProofread::KEEP)->take(1000)->pluck('id');

        if ($old->isNotEmpty()) {
            $this->mine()->whereIn('id', $old)->delete();
        }
    }

    public function again(): void
    {
        $this->reset(['text', 'file', 'result', 'savedId']);
        $this->source = 'text';
        $this->tab = 'check';
    }

    /**
     * Open one of my earlier checks.
     */
    public function openSaved(int $id): void
    {
        Gate::authorize('viewAny', MediaRequest::class);

        $saved = $this->mine()->findOrFail($id);

        $this->result = [
            'changes' => [], 'suggestions' => [], 'summary' => '', 'language' => 'ar', 'ai' => false, 'error' => null, 'localFixes' => [],
            ...(array) $saved->result,
            'original' => $saved->original,
            'corrected' => $saved->corrected,
        ];
        $this->text = $saved->original;
        $this->source = $saved->source;
        $this->savedId = $saved->id;
        $this->tab = 'check';
    }

    public function deleteSaved(int $id): void
    {
        Gate::authorize('viewAny', MediaRequest::class);

        $this->mine()->findOrFail($id)->delete();

        if ($this->savedId === $id) {
            $this->reset(['text', 'result', 'savedId']);
            $this->source = 'text';
        }
    }

    /**
     * The checked text as a Word file.
     */
    public function download(WordText $word): mixed
    {
        Gate::authorize('viewAny', MediaRequest::class);

        $saved = $this->savedId !== null ? $this->mine()->findOrFail($this->savedId) : null;

        if ($saved === null) {
            return null;
        }

        $base = $saved->source !== 'text' ? pathinfo($saved->source, PATHINFO_FILENAME) : 'text';
        $name = (Str::slug($base, '_', 'en') ?: 'text').'_checked.docx';
        $bytes = $word->write($saved->corrected, ($saved->result['language'] ?? 'ar') === 'ar');

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
    }

    /**
     * My checks, newest first.
     *
     * @return Collection<int, MediaProofread>
     */
    #[Computed]
    public function history(): Collection
    {
        return $this->mine()->latest('id')->limit(MediaProofread::KEEP)->get(['id', 'source', 'original', 'created_at']);
    }

    #[Computed]
    public function available(): bool
    {
        return app(Proofreader::class)->isAvailable();
    }

    #[Computed]
    public function remaining(): int
    {
        return app(Proofreader::class)->remaining(auth()->user());
    }

    /**
     * @return Builder<MediaProofread>
     */
    private function mine(): Builder
    {
        return MediaProofread::query()->where('employee_id', (int) auth()->user()->employee_id);
    }

    /**
     * The hub's upload rules, narrowed to Word files only.
     *
     * @return list<mixed>
     */
    private function fileRules(): array
    {
        return ['required', 'file', 'max:5120', 'mimes:docx', 'extensions:docx', new SecureUpload];
    }
};
?>

@php
    $changed = $result !== null && $result['corrected'] !== $result['original'];
    // Phase 7 (UI_SWITCH_MEDIA): hc-hr's tab list (the chosen tab white on a soft shadow inside a surface track,
    // not red) and hc-hr's own <x-button>. Icon-only buttons stay on x-ui.button: hc-hr has no icon-only <x-button>.
    $hcLook = (bool) config('ui-switch.media');
    $tabClass = $hcLook
        ? fn (bool $on): string => 'rounded-md px-3 py-1.5 text-sm font-semibold '.($on ? 'bg-card text-ink shadow-e1' : 'text-ink-2 hover:text-ink')
        : fn (bool $on): string => 'rounded-md px-3 py-1.5 text-sm font-semibold '.($on ? 'bg-primary text-white' : 'text-secondary-dark hover:bg-board-head dark:text-ink');
@endphp

<x-desk.register heading-id="media-proofreader-heading" :title="__('media_requests_proofreader.title')">
    <x-slot:figures>{{ __('media_requests_proofreader.lead') }}</x-slot:figures>

    <div @class(['mb-4 flex flex-wrap', 'gap-2' => ! $hcLook, 'w-fit gap-0.5 rounded-control bg-surface p-0.5' => $hcLook]) role="group" data-test="proofreader-tabs">
        <button type="button" class="{{ $tabClass($tab === 'check') }}" wire:click="$set('tab', 'check')" aria-pressed="{{ $tab === 'check' ? 'true' : 'false' }}" data-test="tab-check">{{ __('media_requests_proofreader.tabs.check') }}</button>
        <button type="button" class="{{ $tabClass($tab === 'history') }}" wire:click="$set('tab', 'history')" aria-pressed="{{ $tab === 'history' ? 'true' : 'false' }}" data-test="tab-history">
            {{ __('media_requests_proofreader.tabs.history') }} ({{ $this->history->count() }})
        </button>
    </div>

    @if ($tab === 'history')
        <x-ui.panel :title="__('media_requests_proofreader.tabs.history')" :count="$this->history->count()">
            <p class="px-4 pt-3 type-meta text-secondary-medium dark:text-ink-muted">{{ __('media_requests_proofreader.history.lead', ['n' => \Modules\MediaRequests\Models\MediaProofread::KEEP]) }}</p>

            @if ($this->history->isEmpty())
                <x-ui.empty-state icon="inbox" :heading="__('media_requests_proofreader.history.empty')" :body="__('media_requests_proofreader.history.empty_body')" />
            @else
                <ul class="divide-y divide-panel-border" data-test="proofreader-history">
                    @foreach ($this->history as $saved)
                        <li class="flex items-center gap-3 px-4 py-2.5" wire:key="check-{{ $saved->id }}">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold" dir="auto">{{ $saved->source === 'text' ? __('media_requests_proofreader.history.pasted') : $saved->source }}</p>
                                <p class="truncate type-meta text-secondary-medium dark:text-ink-muted" dir="auto">{{ Str::limit($saved->original, 120) }}</p>
                            </div>
                            <span class="shrink-0 type-meta text-secondary-medium dark:text-ink-muted">{{ $saved->created_at?->diffForHumans() }}</span>
                            @if ($hcLook)
                                <x-button variant="outline" size="sm" wire:click="openSaved({{ $saved->id }})" target="openSaved({{ $saved->id }})" data-test="check-open">{{ __('media_requests_proofreader.history.open') }}</x-button>
                            @else
                                <x-ui.button tone="ghost" size="sm" wire:click="openSaved({{ $saved->id }})" data-test="check-open">{{ __('media_requests_proofreader.history.open') }}</x-ui.button>
                            @endif
                            <x-ui.confirm-action :title="__('media_requests_proofreader.history.delete_title')" :message="__('media_requests_proofreader.history.delete_confirm')" confirm="deleteSaved({{ $saved->id }})" :confirm-label="__('media_requests_proofreader.history.delete')" tone="danger">
                                <x-ui.button tone="ghost" size="sm" icon="trash" :aria-label="__('media_requests_proofreader.history.delete')" data-test="check-delete" />
                            </x-ui.confirm-action>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.panel>
    @else
        <div class="space-y-4">
            @if (! $this->available)
                <x-ui.alert>{{ __('media_requests_proofreader.unavailable') }}</x-ui.alert>
            @endif

            <form wire:submit="check" class="space-y-4">
                <x-ui.form-textarea :label="__('media_requests_proofreader.text')" :help="__('media_requests_proofreader.text_help', ['n' => number_format(\Modules\MediaRequests\Support\Assistant\Proofreader::MaxChars)])" wire:model="text" rows="8" maxlength="{{ \Modules\MediaRequests\Support\Assistant\Proofreader::MaxChars }}" dir="auto" required />

                <x-ui.form-file :label="__('media_requests_proofreader.file')" :help="__('media_requests_proofreader.file_help')" wire:model="file" accept=".docx" :types="__('media_requests_proofreader.file_types')" max-size="5 MB" />

                <div class="flex flex-wrap items-center gap-3">
                    @if ($hcLook)
                        <x-button type="submit" icon="check-circle" target="check" :disabled="! $this->available" data-test="proofreader-check">{{ __('media_requests_assistant.check') }}</x-button>
                        @if ($result !== null || $text !== '')
                            <x-button variant="outline" wire:click="again">{{ __('media_requests_proofreader.again') }}</x-button>
                        @endif
                    @else
                    <x-ui.button type="submit" tone="primary" icon="check-circle" wire:loading.attr="disabled" wire:target="check" :disabled="! $this->available" data-test="proofreader-check">
                        <span wire:loading.remove wire:target="check">{{ __('media_requests_assistant.check') }}</span>
                        <span wire:loading wire:target="check">{{ __('media_requests_assistant.checking') }}</span>
                    </x-ui.button>
                    @if ($result !== null || $text !== '')
                        <x-ui.button type="button" tone="ghost" wire:click="again">{{ __('media_requests_proofreader.again') }}</x-ui.button>
                    @endif
                    @endif
                    <span class="type-meta text-secondary-medium dark:text-ink-muted">{{ trans_choice('media_requests_assistant.left', $this->remaining) }}</span>
                </div>
                <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('media_requests_assistant.privacy') }}</p>
            </form>

            @if ($result !== null)
                <x-ui.panel :title="__('media_requests_assistant.corrected')" data-test="proofreader-result">
                    <div class="space-y-3 p-4" x-data="{ copied: false }">
                        @if ($result['error'] !== null)
                            <p class="text-sm" role="status">{{ __('media_requests_assistant.error.'.$result['error']) }}</p>
                        @endif

                        @if (! $changed)
                            @if ($result['error'] === null)
                                <p class="text-sm">{{ __('media_requests_assistant.no_changes') }}</p>
                            @endif
                        @else
                            <p class="whitespace-pre-line text-sm" dir="auto" x-ref="corrected" data-test="proofreader-corrected">{{ $result['corrected'] }}</p>
                        @endif

                        @if ($result['summary'] !== '')
                            <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ $result['summary'] }}</p>
                        @endif

                        @if ($result['changes'] !== [])
                            <div>
                                <h3 class="text-sm font-semibold">{{ __('media_requests_assistant.changes') }}</h3>
                                <ul class="mt-1 list-disc space-y-1 ps-5 text-sm" dir="auto">
                                    @foreach ($result['changes'] as $change)
                                        <li>{{ $change['before'] }} → {{ $change['after'] }} <span class="text-secondary-medium dark:text-ink-muted">{{ $change['note'] }}</span></li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($result['suggestions'] !== [])
                            <div>
                                <h3 class="text-sm font-semibold">{{ __('media_requests_assistant.suggestions') }}</h3>
                                <ul class="mt-1 list-disc space-y-1 ps-5 text-sm" dir="auto">
                                    @foreach ($result['suggestions'] as $suggestion)
                                        <li>{{ $suggestion }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if ($result['error'] === null && $savedId === null)
                            <p class="type-meta text-secondary-medium dark:text-ink-muted">{{ __('media_requests_proofreader.no_employee') }}</p>
                        @endif

                        <div class="flex flex-wrap items-center gap-2">
                            @if ($changed && $hcLook)
                                <x-button variant="outline" size="sm" icon="file" :loading="false" x-on:click="navigator.clipboard.writeText($refs.corrected.innerText); copied = true; setTimeout(() => copied = false, 2000)">
                                    <span x-show="! copied">{{ __('media_requests_proofreader.copy') }}</span>
                                    <span x-show="copied" x-cloak>{{ __('media_requests_proofreader.copied') }}</span>
                                </x-button>
                            @elseif ($changed)
                                <x-ui.button type="button" tone="ghost" size="sm" icon="clipboard" x-on:click="navigator.clipboard.writeText($refs.corrected.innerText); copied = true; setTimeout(() => copied = false, 2000)">
                                    <span x-show="! copied">{{ __('media_requests_proofreader.copy') }}</span>
                                    <span x-show="copied" x-cloak>{{ __('media_requests_proofreader.copied') }}</span>
                                </x-ui.button>
                            @endif
                            @if ($savedId !== null)
                                @if ($hcLook)
                                    <x-button variant="outline" size="sm" icon="file" wire:click="download" data-test="proofreader-download">{{ __('media_requests_proofreader.download') }}</x-button>
                                @else
                                    <x-ui.button type="button" tone="ghost" size="sm" icon="arrow-down-tray" wire:click="download" data-test="proofreader-download">{{ __('media_requests_proofreader.download') }}</x-ui.button>
                                @endif
                            @endif
                        </div>
                    </div>
                </x-ui.panel>
            @endif
        </div>
    @endif
</x-desk.register>
