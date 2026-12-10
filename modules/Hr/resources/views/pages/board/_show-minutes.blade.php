{{-- 3. The minutes: free narrative sections, then the follow-up table. Draft for the writers until published. Drawn inside hr::board.show. --}}
@if ($minutesVisible && ! $meeting->isCancelled())
    <x-ui.panel class="flex flex-col gap-4 p-5" aria-labelledby="board-minutes-title" data-testid="board-minutes">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 id="board-minutes-title" class="font-semibold">{{ __('hr_board.minutes.title') }}</h2>
            @if ($meeting->isPublished())
                <x-ui.tone-badge tone="good" icon="check">{{ __('hr_board.minutes.published-badge') }}</x-ui.tone-badge>
            @else
                <x-ui.tone-badge tone="warn" icon="clock">{{ __('hr_board.minutes.draft') }}</x-ui.tone-badge>
            @endif
        </div>

        @foreach ($sections as $section)
            <article class="flex flex-col gap-1 border-t border-panel-border pt-3" wire:key="sec-{{ $section->id }}">
                <div class="flex items-start justify-between gap-2">
                    <h3 class="font-semibold">{{ $loop->iteration }}. {{ $section->title }}</h3>
                    @if ($canWrite)
                        <div class="flex gap-1">
                            <x-button variant="ghost" size="icon" icon="arrow-up" wire:click="moveSection({{ $section->id }}, -1)" :disabled="$loop->first" :aria-label="__('hr_board.minutes.move-up')"  />
                            <x-button variant="ghost" size="icon" icon="arrow-down" wire:click="moveSection({{ $section->id }}, 1)" :disabled="$loop->last" :aria-label="__('hr_board.minutes.move-down')"  />
                            <x-button variant="ghost" size="sm" wire:click="editSection({{ $section->id }})">{{ __('hr_board.edit') }}</x-button>
                            <x-button variant="ghost" size="sm" wire:click="removeSection({{ $section->id }})" wire:confirm="{{ __('hr_board.minutes.remove-confirm') }}">{{ __('hr_board.remove') }}</x-button>
                        </div>
                    @endif
                </div>
                <div class="whitespace-pre-line">{{ $section->body }}</div>
            </article>
        @endforeach

        @if ($canWrite)
            {{--
                A section being edited is saved as it is typed. A new one is kept in this browser until it is added,
                so a reload or a lost connection does not take the paragraph with it; leaving with it unsaved asks first.
            --}}
            <form wire:submit="saveSection" class="flex flex-col gap-3 rounded-panel border border-panel-border p-4" data-testid="board-section-form"
                  x-data="{
                      key: 'board-draft-{{ $meeting->id }}',
                      init() {
                          if (! $wire.sectionId && ! $wire.sectionBody) {
                              let saved = null;
                              try { saved = JSON.parse(localStorage.getItem(this.key) || 'null'); } catch (e) {}
                              if (saved) { $wire.sectionTitle = saved.title || ''; $wire.sectionBody = saved.body || ''; }
                          }
                          $watch('$wire.sectionTitle', () => this.keep());
                          $watch('$wire.sectionBody', () => this.keep());
                          window.addEventListener('beforeunload', (e) => { if (! $wire.sectionId && ($wire.sectionBody || '').trim() !== '') { e.preventDefault(); e.returnValue = ''; } });
                      },
                      keep() {
                          if ($wire.sectionId) return;
                          const body = ($wire.sectionBody || '').trim(), title = ($wire.sectionTitle || '').trim();
                          try { body || title ? localStorage.setItem(this.key, JSON.stringify({ title, body })) : localStorage.removeItem(this.key); } catch (e) {}
                      },
                      forget() {
                          try { localStorage.removeItem(this.key); } catch (e) {}
                      },
                  }"
                  x-on:board-section-saved.window="forget()">
                @if ($templates !== [])
                    <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('hr_board.minutes.templates') }}">
                        @foreach ($templates as $index => $template)
                            <x-button variant="ghost" size="sm" wire:click="useTemplate({{ $index }})">{{ $template }}</x-button>
                        @endforeach
                    </div>
                @endif
                <x-ui.form-input :label="__('hr_board.minutes.section-title')" required :placeholder="__('hr_board.minutes.section-title-example')" wire:model="sectionTitle" />
                @if ($sectionId)
                    <x-ui.form-textarea :label="__('hr_board.minutes.section-body')" rows="8" wire:model.live.debounce.1500ms="sectionBody" />
                    <p class="text-sm {{ $muted }}" wire:loading.remove wire:target="sectionBody">{{ __('hr_board.minutes.autosaved') }}</p>
                    <p class="text-sm {{ $muted }}" wire:loading wire:target="sectionBody">{{ __('hr_board.minutes.saving') }}</p>
                @else
                    <x-ui.form-textarea :label="__('hr_board.minutes.section-body')" rows="8" wire:model="sectionBody" />
                @endif
                <div>
                    <x-button variant="quiet" type="submit">{{ $sectionId ? __('hr_board.save') : __('hr_board.minutes.add-section') }}</x-button>
                </div>
            </form>
        @endif

        {{-- The follow-up table --}}
        <div class="flex flex-col gap-3 border-t border-panel-border pt-4">
            <h3 class="font-semibold">{{ __('hr_board.minutes.follow-title') }}</h3>
            @if ($followUps->isNotEmpty())
                <div class="overflow-x-auto">
                    <table class="w-full text-start text-sm">
                        <thead>
                            <tr class="{{ $muted }}">
                                <th class="p-2 text-start font-medium">{{ __('hr_board.minutes.follow-topic') }}</th>
                                <th class="p-2 text-start font-medium">{{ __('hr_board.minutes.follow-party') }}</th>
                                <th class="p-2 text-start font-medium">{{ __('hr_board.minutes.follow-required') }}</th>
                                <th class="p-2 text-start font-medium">{{ __('hr_board.follow.status-title') }}</th>
                                @if ($canWrite)
                                    <th class="p-2"><span class="sr-only">{{ __('hr_board.edit') }}</span></th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($followUps as $row)
                                @php
                                    [$tone, $icon] = $followTone[$row->status] ?? ['warn', 'clock'];
                                @endphp
                                <tr class="border-t border-panel-border" wire:key="fu-{{ $row->id }}">
                                    <td class="p-2 font-semibold">{{ $row->topic }}</td>
                                    <td class="p-2">
                                        {{ $row->party }}
                                        @if ($row->employee_id)
                                            <span class="text-sm {{ $muted }}">· {{ __('hr_board.follow.linked') }}</span>
                                        @endif
                                    </td>
                                    <td class="p-2">{{ $row->required }}</td>
                                    <td class="p-2"><x-ui.tone-badge :tone="$tone" :icon="$icon">{{ __('hr_board.follow.status.'.$row->status) }}</x-ui.tone-badge></td>
                                    @if ($canWrite)
                                        <td class="whitespace-nowrap p-2">
                                            <x-button variant="ghost" size="sm" wire:click="editFollowUp({{ $row->id }})">{{ __('hr_board.edit') }}</x-button>
                                            <x-button variant="ghost" size="sm" wire:click="removeFollowUp({{ $row->id }})" wire:confirm="{{ __('hr_board.minutes.remove-confirm') }}">{{ __('hr_board.remove') }}</x-button>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm {{ $muted }}">{{ __('hr_board.minutes.no-follow-ups') }}</p>
            @endif

            @if ($canWrite)
                <form wire:submit="saveFollowUp" class="grid gap-3 rounded-panel border border-panel-border p-4 @lg:grid-cols-3">
                    <x-ui.form-input :label="__('hr_board.minutes.follow-topic')" required wire:model="followUpTopic" />
                    {{-- Pick a board member from the list (they are told when the minutes come out), or type a department, person or body. --}}
                    <x-ui.form-input :label="__('hr_board.minutes.follow-party')" :help="__('hr_board.follow.party-hint')" list="board-people-{{ $meeting->id }}" autocomplete="off" wire:model="followUpParty" />
                    <datalist id="board-people-{{ $meeting->id }}">
                        @foreach ($employeeNames as $name)
                            <option value="{{ $name }}"></option>
                        @endforeach
                    </datalist>
                    <x-ui.form-input :label="__('hr_board.minutes.follow-required')" wire:model="followUpRequired" />
                    <div class="@lg:col-span-3">
                        <x-button variant="quiet" type="submit">{{ $followUpId ? __('hr_board.save') : __('hr_board.minutes.add-follow-up') }}</x-button>
                    </div>
                </form>
            @endif
        </div>

        @if ($canWrite)
            <div class="flex flex-col gap-3 border-t border-panel-border pt-4">
                <form wire:submit="saveMinutesHeader" class="flex flex-wrap items-end gap-2">
                    <x-ui.form-input class="min-w-60 flex-1" :label="__('hr_board.minutes.prepared-by')" wire:model="preparedBy" />
                    <x-button variant="ghost" type="submit">{{ __('hr_board.save') }}</x-button>
                </form>

                <flux:checkbox wire:model="sendEmail" :label="__('hr_board.minutes.send-email')" />

                @if ($started)
                    @if ($unmarkedWarning)
                        <p class="flex items-start gap-2 text-sm font-semibold" role="status" data-testid="board-unmarked-warning">
                            <flux:icon name="exclamation-triangle" class="mt-0.5 size-4 shrink-0" />
                            <span>{{ $unmarkedWarning }}</span>
                        </p>
                    @endif
                    <div>
                        <x-button variant="primary" wire:click="publish" wire:confirm="{{ $publishConfirm }}">{{ __('hr_board.minutes.publish') }}</x-button>
                    </div>
                    <p class="text-sm {{ $muted }}">{{ __('hr_board.minutes.publish-help') }}</p>
                    @error('publish')
                        <p class="text-sm font-medium text-status-critical" role="alert">{{ $message }}</p>
                    @enderror
                @else
                    <p class="text-sm {{ $muted }}" data-testid="board-publish-not-yet">{{ __('hr_board.locks.publish-before-start') }}</p>
                @endif
            </div>
        @endif
    </x-ui.panel>
@endif
