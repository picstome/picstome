{{-- Owner modal to rename a person, merge it into another, or remove a face
     that the clusterer put in the wrong group. --}}
<x-ts-modal name="edit-person" class="w-full sm:max-w-lg">
    <div class="space-y-5" data-person-editor>
        <div>
            <x-ts-heading size="lg">{{ __('Edit person') }}</x-ts-heading>
            <x-ts-subheading>
                {{ __('Give this person a name, link them to a client, or fix which faces belong together.') }}
            </x-ts-subheading>
        </div>

        @if ($this->editingPerson)
            <form wire:submit="savePerson" class="space-y-4">
                <x-ts-input
                    wire:model="personName"
                    :label="__('Name')"
                    :placeholder="__('For example, Ana')"
                    maxlength="100"
                    data-person-name-input
                />
                <x-ts-error name="personName" />

                <div data-person-client-field>
                    <x-ts-select
                        wire:model="personCustomerId"
                        :label="__('Client')"
                        searchable
                        data-person-client-select
                    >
                        <x-ts-select-option value="">{{ __('No client') }}</x-ts-select-option>
                        @foreach ($this->customers as $customer)
                            <x-ts-select-option value="{{ $customer->id }}">
                                {{ $customer->name }}{{ $customer->email ? " ({$customer->email})" : '' }}
                            </x-ts-select-option>
                        @endforeach
                    </x-ts-select>
                    <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                        {{ __('Linking a client uses the client name in the gallery. Only the photographer can change this link.') }}
                    </p>
                    <x-ts-error name="personCustomerId" />
                </div>

                <div class="flex justify-end">
                    <x-ts-button type="submit" variant="primary" icon="check" data-person-save>
                        {{ __('Save person') }}
                    </x-ts-button>
                </div>
            </form>

            <div class="border-t border-zinc-200 pt-4 dark:border-white/10">
                <p class="mb-2 text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Faces in this group') }}</p>
                <p class="mb-3 text-xs text-zinc-500 dark:text-zinc-400">
                    {{ __('Remove a face if it is not this person. Removed faces will not be added to this group again.') }}
                </p>

                <div class="grid max-h-56 grid-cols-3 gap-2 overflow-y-auto pr-1 sm:grid-cols-4">
                    @foreach ($this->editingPerson->faces as $face)
                        <div class="group relative overflow-hidden rounded-xl bg-zinc-100 dark:bg-white/10" wire:key="person-face-{{ $face->id }}">
                            <button
                                type="button"
                                wire:click="removePersonFace({{ $face->id }})"
                                wire:confirm="{{ __('Remove this face from the person?') }}"
                                class="block aspect-square w-full"
                                title="{{ __('Remove this face') }}"
                                aria-label="{{ __('Remove this face') }}"
                                data-person-remove-face="{{ $face->id }}"
                            >
                                <span class="relative block size-full">
                                    <x-face-avatar :face="$face" :$gallery />
                                </span>
                            </button>
                            <span class="absolute right-1 bottom-1 grid size-5 place-items-center rounded-full bg-black/50 text-white opacity-0 transition group-hover:opacity-100">
                                <x-icon name="x-mark" class="size-3" />
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>

            @if ($this->mergeTargets->isNotEmpty())
                <form wire:submit="mergePerson" class="space-y-3 border-t border-zinc-200 pt-4 dark:border-white/10" data-person-merge-form>
                    <div>
                        <p class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('Merge with another person') }}</p>
                        <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">
                            {{ __('Use this when the same guest was split into two groups. All faces and photos will move to the person you choose.') }}
                        </p>
                    </div>

                    <x-ts-input
                        wire:model.live.debounce.200ms="mergeSearch"
                        :placeholder="__('Search people')"
                        icon="magnifying-glass"
                        data-merge-search
                    />

                    <div class="max-h-64 space-y-1 overflow-y-auto rounded-xl border border-zinc-200 p-1.5 dark:border-white/10" data-merge-targets>
                        @forelse ($this->filteredMergeTargets as $mergeTarget)
                            @php
                                $selectedMerge = (int) $mergePersonInto === (int) $mergeTarget->id;
                                $mergeLabel = $mergeTarget->displayName();
                            @endphp
                            <button
                                type="button"
                                wire:click="chooseMergeTarget({{ $mergeTarget->id }})"
                                aria-pressed="{{ $selectedMerge ? 'true' : 'false' }}"
                                class="flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left transition {{ $selectedMerge ? 'bg-brand-green/10 ring-brand-green ring-1' : 'hover:bg-zinc-100 dark:hover:bg-white/5' }}"
                                data-merge-target="{{ $mergeTarget->id }}"
                                wire:key="merge-target-{{ $mergeTarget->id }}"
                            >
                                <span class="relative block size-10 shrink-0 overflow-hidden rounded-full bg-zinc-200 dark:bg-white/10">
                                    <x-face-avatar :face="$mergeTarget->coverFace" :$gallery />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-medium text-zinc-900 dark:text-white">{{ $mergeLabel }}</span>
                                    <span class="block text-[11px] text-zinc-500 dark:text-zinc-400">
                                        {{ $mergeTarget->photos_count === 1 ? __('1 photo') : __(':count photos', ['count' => $mergeTarget->photos_count]) }}
                                    </span>
                                </span>
                                @if ($selectedMerge)
                                    <x-icon name="check-circle" class="text-brand-green dark:text-brand-sage size-5 shrink-0" />
                                @endif
                            </button>
                        @empty
                            <p class="px-2 py-4 text-center text-xs text-zinc-500 dark:text-zinc-400" data-merge-empty>
                                {{ __('No people match your search.') }}
                            </p>
                        @endforelse
                    </div>
                    <x-ts-error name="mergePersonInto" />

                    @if ($this->selectedMergeTarget)
                        <div class="rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200" data-merge-confirm>
                            {{ __('All faces and photos from :source will move to :target. :source will be deleted.', [
                                'source' => $this->editingPerson->displayName(),
                                'target' => $this->selectedMergeTarget->displayName(),
                            ]) }}
                        </div>
                    @endif

                    <div class="flex justify-end">
                        <x-ts-button
                            type="submit"
                            variant="secondary"
                            icon="arrow-path"
                            :disabled="! $this->selectedMergeTarget"
                            wire:confirm="{{ __('Merge this person into the selected person? All faces and photos will move.') }}"
                            data-person-merge
                        >
                            {{ __('Merge people') }}
                        </x-ts-button>
                    </div>
                </form>
            @endif
        @endif

        <div class="flex justify-end border-t border-zinc-200 pt-4 dark:border-white/10">
            <x-ts-button type="button" variant="subtle" wire:click="closePersonEditor">
                {{ __('Close') }}
            </x-ts-button>
        </div>
    </div>
</x-ts-modal>
