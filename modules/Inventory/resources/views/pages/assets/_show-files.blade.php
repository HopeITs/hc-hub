{{--
    The asset show page's Files tab: photos for anyone who may view the asset,
    documents (the invoice) and the upload / remove controls for a manager.
    Included by ⚡show.blade.php with $record and $files (photos, documents).
--}}
@use('App\Enums\FileType')
@use('Illuminate\Support\Number')

@php
    $muted = 'text-secondary-medium dark:text-ink-muted';
    $canManage = auth()->user()->can('update', $record);
    $groups = ['photos' => $files['photos']] + ($canManage ? ['documents' => $files['documents']] : []);
    $viewable = [FileType::Jpg, FileType::Png, FileType::Pdf];
@endphp

<div class="flex flex-col gap-4" data-test="asset-files">
    @if ($canManage)
        <x-card :title="__('inventory.assets.files.upload')">
            <form wire:submit="uploadFile" class="flex flex-col gap-3" data-test="upload-file" novalidate>
                <x-ui.form-select wire:model="uploadKind" :label="__('inventory.assets.files.kind')" required>
                    <option value="photo">{{ __('inventory.assets.files.kind_photo') }}</option>
                    <option value="document">{{ __('inventory.assets.files.kind_document') }}</option>
                </x-ui.form-select>

                <x-ui.form-file wire:model="upload" :label="__('inventory.assets.files.file')" :types="__('inventory.assets.files.types')" :max-size="__('inventory.assets.files.max_size')" required />

                <div>
                    <x-button type="submit" variant="primary" icon="arrow-up-tray" target="uploadFile" data-test="submit-upload">{{ __('inventory.assets.files.upload') }}</x-button>
                </div>
            </form>
        </x-card>
    @endif

    <x-card flush :title="__('inventory.assets.show.tabs.files')">
        <div class="flex flex-col gap-4 p-4">
            @foreach ($groups as $group => $media)
                <div class="flex flex-col gap-2" data-file-group="{{ $group }}">
                    <p class="text-xs font-semibold {{ $muted }}">{{ __('inventory.assets.files.'.$group) }}</p>

                    @if ($media->isEmpty())
                        <p class="text-sm {{ $muted }}">{{ __('inventory.assets.files.empty') }}</p>
                    @else
                        <ul class="flex flex-col gap-1">
                            @foreach ($media as $file)
                                <li class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm" wire:key="file-{{ $file->id }}">
                                    <flux:icon.paper-clip variant="micro" class="size-4 shrink-0" aria-hidden="true" />
                                    <a class="min-w-0 break-all underline" dir="auto" href="{{ route('inventory.assets.files.download', [$record->id, $file->id]) }}" data-test="download-file">{{ $file->original_name }}</a>
                                    @if (in_array($file->type, $viewable, true))
                                        <a class="text-xs underline" href="{{ route('inventory.assets.files.download', [$record->id, $file->id, 'view' => 1]) }}" target="_blank" rel="noopener">{{ __('inventory.assets.files.preview') }}</a>
                                    @endif
                                    @if ($file->size !== null)
                                        <span class="text-xs tabular-nums {{ $muted }}">{{ Number::fileSize($file->size, precision: 1) }}</span>
                                    @endif
                                    @if ($file->uploaded_at !== null)
                                        <span class="text-xs {{ $muted }}">{{ $file->uploaded_at->translatedFormat(__('formats.date')) }}</span>
                                    @endif
                                    @if ($canManage)
                                        <x-button variant="ghost" size="sm" icon="trash" wire:click="removeFile({{ $file->id }})" wire:confirm="{{ __('inventory.assets.files.confirm_remove') }}" target="removeFile" :aria-label="__('inventory.assets.files.remove', ['name' => $file->original_name])" data-test="remove-file" />
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endforeach

            @unless ($canManage)
                <p class="text-xs {{ $muted }}">{{ __('inventory.assets.files.documents_hint') }}</p>
            @endunless
        </div>
    </x-card>
</div>
