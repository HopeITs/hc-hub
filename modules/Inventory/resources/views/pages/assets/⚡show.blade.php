<?php

use App\Enums\FileType;
use App\Enums\MediaCollection;
use App\Models\Media;
use App\Rules\SecureUpload;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Modules\Hr\Models\Employee;
use Modules\Inventory\Models\Asset;
use Modules\Inventory\Support\AssetFiles;

/*
 * One page per asset: what it is, where it is, who holds it, plus notes, files
 * and its activity. Loaded only through Asset::visibleTo, so an asset outside
 * the user's scope (or a foreign id) is a 404; a visible one they may not view
 * is a 403. The id is locked and every request reads the record again, so a
 * holder who hands the device back loses the page at once. Only the active
 * tab's body renders. Photos are shown to anyone who may view the asset;
 * documents (the invoice shows the price) and the upload / remove controls
 * need `update`.
 */
new #[Layout('layouts::desk'), Title('inventory.assets.show.title')] class extends Component {
    use WithFileUploads;

    public const TABS = ['details', 'custody', 'notes', 'files', 'activity'];

    #[Locked]
    public int $assetId;

    #[Url(except: 'details')]
    public string $tab = 'details';

    /** The file chosen in the files tab (a Livewire temporary upload). */
    public $upload = null;

    /** 'photo' or 'document'. */
    public string $uploadKind = 'photo';

    public function mount(int $asset): void
    {
        $record = Asset::query()->visibleTo(Auth::user())->findOrFail($asset);

        Gate::authorize('view', $record);

        $this->assetId = $record->id;
        $this->normaliseTab();
    }

    public function updatedTab(): void
    {
        $this->normaliseTab();
    }

    /**
     * Store the chosen file on the asset, as a photo or a document.
     */
    public function uploadFile(): void
    {
        $record = $this->loadRecord();

        Gate::authorize('update', $record);

        $this->validate(['uploadKind' => ['required', Rule::in(['photo', 'document'])]]);

        $isPhoto = $this->uploadKind === 'photo';
        $types = implode(',', $isPhoto ? [FileType::Jpg->value, FileType::Png->value] : FileType::values());

        $this->validate(
            ['upload' => ['required', 'bail', 'file', 'max:5120', 'mimes:'.$types, 'extensions:'.$types, new SecureUpload]],
            ['upload.required' => __('inventory.assets.files.validation.required')],
            ['upload' => __('inventory.assets.files.file')],
        );

        app(AssetFiles::class)->attach($record, Auth::user(), $isPhoto ? MediaCollection::Photo : MediaCollection::Other, $this->upload);

        $this->reset('upload');
        unset($this->files);

        Flux::toast(variant: 'success', text: __('inventory.assets.files.toasts.uploaded'));
    }

    /**
     * Remove one file of this asset; a media id of another record is a 404.
     */
    public function removeFile(int $mediaId): void
    {
        $record = $this->loadRecord();

        Gate::authorize('update', $record);

        app(AssetFiles::class)->remove($record, Auth::user(), $mediaId);

        unset($this->files);

        Flux::toast(variant: 'success', text: __('inventory.assets.files.toasts.removed'));
    }

    /**
     * The asset with what the header and the details tab print.
     */
    #[Computed]
    public function record(): Asset
    {
        return $this->loadRecord(['category:id,name_en,name_ar,has_specs', 'city:id,name_en,name_ar', 'center:id,name_en,name_ar', 'employee:'.implode(',', Employee::NameColumns)]);
    }

    /**
     * The files tab's rows in one query: photos for anyone who may view the
     * asset, documents only for someone who may update it.
     *
     * @return array{photos: Collection<int, Media>, documents: Collection<int, Media>}
     */
    #[Computed]
    public function files(): array
    {
        $collections = [MediaCollection::Photo->value];

        if (Auth::user()->can('update', $this->record)) {
            $collections[] = MediaCollection::Other->value;
        }

        $files = $this->record->files()->whereIn('collection', $collections)->get();

        return [
            'photos' => $files->filter(fn ($media): bool => $media->collection === MediaCollection::Photo)->values(),
            'documents' => $files->filter(fn ($media): bool => $media->collection === MediaCollection::Other)->values(),
        ];
    }

    /**
     * @return list<array{key: string, label: string, test: string}>
     */
    #[Computed]
    public function tabs(): array
    {
        return array_map(
            fn (string $key): array => ['key' => $key, 'label' => __('inventory.assets.show.tabs.'.$key), 'test' => 'asset-tab-'.$key],
            self::TABS,
        );
    }

    /**
     * @param  list<string>  $with
     */
    protected function loadRecord(array $with = []): Asset
    {
        return Asset::query()->visibleTo(Auth::user())->with($with)->findOrFail($this->assetId);
    }

    protected function normaliseTab(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'details';
        }
    }
};
?>

@use('App\Support\BackUrl')
@use('Illuminate\Support\HtmlString')
@use('Modules\Inventory\Support\AssetHolder')

@php
    $record = $this->record;
    $holder = AssetHolder::name($record);
    $location = trim($record->city->name.($record->center !== null ? ' · '.$record->center->name : ''), ' ·');
    $brandModel = trim($record->brand.' '.$record->model);
    $subtitle = $record->category->name.($brandModel !== '' ? ' · '.$brandModel : '');
    $title = new HtmlString('<span dir="ltr">'.e($record->asset_tag).'</span>');
@endphp

<section class="@container/show flex flex-col gap-5" data-asset-show>
    <x-ui.detail-header
        :back="BackUrl::for(route('inventory.assets.index'))"
        :breadcrumbs="[
            ['label' => __('inventory.assets.title'), 'url' => route('inventory.assets.index')],
            ['label' => $record->asset_tag],
        ]"
        :title="$title"
        :subtitle="$subtitle"
    >
        <x-slot:badge>
            <x-inventory::status-badge :status="$record->status" />
        </x-slot:badge>

        <x-slot:meta>
            <span data-test="header-holder"><span class="font-medium">{{ __('inventory.assets.columns.holder') }}:</span> <span dir="auto">{{ $holder !== '' ? $holder : '—' }}</span></span>
            <span data-test="header-location"><span class="font-medium">{{ __('inventory.assets.columns.location') }}:</span> <span dir="auto">{{ $location }}</span></span>
            <span data-test="header-condition"><span class="font-medium">{{ __('inventory.assets.form.fields.condition') }}:</span> {{ $record->condition->label() }}</span>
            <span data-test="header-verified"><span class="font-medium">{{ __('inventory.assets.columns.last_verified') }}:</span> {{ $record->last_verified_at?->translatedFormat(__('formats.date')) ?? __('inventory.assets.show.never_verified') }}</span>
        </x-slot:meta>

        <x-slot:actions>
            @can('update', $record)
                <x-button variant="quiet" icon="pencil-square" :href="route('inventory.assets.edit', $record->id)" wire:navigate data-test="edit-asset">{{ __('common.edit') }}</x-button>
            @endcan
        </x-slot:actions>

        {{-- I07 (assign, return), I12 (transfer) and I13 (dispose) add <flux:menu.item> entries in an
             <x-slot:menu> here, destructive ones in <x-slot:menuDanger>. --}}
    </x-ui.detail-header>

    <x-ui.relation-tabs :tabs="$this->tabs" :active="$tab" />

    @if ($tab === 'details')
        @include('inventory::pages.assets._show-details', ['record' => $record])
    @elseif ($tab === 'custody')
        @include('inventory::pages.assets._show-custody', ['record' => $record, 'holder' => $holder])
    @elseif ($tab === 'notes')
        @include('inventory::pages.assets._show-notes', ['record' => $record])
    @elseif ($tab === 'files')
        @include('inventory::pages.assets._show-files', ['record' => $record, 'files' => $this->files])
    @elseif ($tab === 'activity')
        @include('inventory::pages.assets._show-activity', ['record' => $record])
    @endif
</section>
