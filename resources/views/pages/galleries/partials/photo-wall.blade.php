    {{-- The views also render when everything is archived: the archived view is
         the only way back to those photos. --}}
    @if ($this->totalPhotos > 0 || $this->totalArchived > 0 || $activeTab === 'manage')
        {{-- Tabs, view switches and filter controls share one sticky row, so the
             controls stay reachable while culling a long wall. --}}
        <div class="bg-brand-paper/95 dark:bg-brand-night/95 sticky top-0 z-20 -mx-6 mt-8 px-6 backdrop-blur-md lg:-mx-8 lg:px-8">
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-zinc-800/10 pb-1 dark:border-white/20">
                <div class="min-w-0 grow">
                    <x-gallery-tabs
                        :favorites-count="$this->totalFavorites"
                        :selection-limit="$gallery->share_selection_limit"
                        :show-people="$this->canUsePeopleFeature"
                        :people-count="$this->canUsePeopleFeature ? $this->totalPeople : 0"
                        :comments-count="$this->totalComments()"
                        :archived-count="$this->totalArchived"
                        :active-tab="$activeTab"
                        :favorites-as-filter="true"
                        :favorites-filter-active="$favoritesOnly"
                        :comments-filter-active="$commentsOnly"
                        :people-filter-active="$peoplePanelOpen || $personIds !== []"
                        :manage-active="$activeTab === 'manage'"
                        :bordered="false"
                    />
                </div>

                @if ($activeTab !== 'manage')
                    <div class="ml-auto flex min-w-0 max-w-full flex-wrap items-center justify-end gap-1.5">
                        <div
                            x-cloak
                            x-show="$wire.activeTab === 'all'"
                            x-transition.opacity.duration.150ms
                            class="min-w-0 max-w-full"
                        >
                            <x-gallery-filter-bar
                                :rating="$ratingFilter"
                                :sort-field="$sortField"
                                :sort-direction="$sortDirection"
                                :all-count="$this->filteredPhotoCount"
                                :all-total="$this->totalPhotos"
                                :has-filters="$this->hasActiveFilters"
                            />
                        </div>

                        <span
                            @if ($activeTab === 'all') aria-hidden="true" class="mx-0.5 h-5 w-px shrink-0 bg-zinc-200 dark:bg-white/15" @else hidden @endif
                        ></span>

                        @if ($this->totalFavorites > 0)
                            <x-ts-modal-trigger name="favorite-list">
                                <button
                                    type="button"
                                    class="inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-full border border-zinc-200/80 bg-white/70 text-zinc-500 transition hover:border-brand-green/30 hover:bg-brand-green/10 hover:text-brand-green hover:shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-green/40 dark:border-white/10 dark:bg-white/5 dark:text-zinc-400 dark:hover:border-brand-sage/40 dark:hover:bg-brand-sage/10 dark:hover:text-brand-sage"
                                    x-tooltip="{{ __('Export favorites') }}"
                                    aria-label="{{ __('Export favorites') }}"
                                    data-export-favorites
                                    @if ($favoritesOnly) data-export-favorites-content @endif
                                >
                                    <x-icon name="arrow-down-tray" class="size-4" />
                                </button>
                            </x-ts-modal-trigger>
                        @endif

                        @if ($this->syncEnabled)
                            <button
                                type="button"
                                @click="$wire.showTab('sync'); $dispatch('gallery-tab-changed')"
                                x-bind:data-current="$wire.activeTab === 'sync'"
                                @class([
                                    'inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-full border transition focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-green/40',
                                    'border-brand-green/40 bg-brand-green/10 text-brand-green dark:border-brand-sage/40 dark:bg-brand-sage/10 dark:text-brand-sage' => $activeTab === 'sync',
                                    'border-zinc-200/80 bg-white/70 text-zinc-500 hover:border-brand-green/30 hover:bg-brand-green/10 hover:text-brand-green hover:shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-zinc-400 dark:hover:border-brand-sage/40 dark:hover:bg-brand-sage/10 dark:hover:text-brand-sage' => $activeTab !== 'sync',
                                ])
                                aria-label="{{ __('Sync') }}"
                                x-tooltip="{{ __('Sync') }}"
                                data-sync-tab
                            >
                                <x-icon name="arrow-path" class="size-4" />
                            </button>
                        @endif

                        <button
                            type="button"
                            @click="$wire.showTab('download'); $dispatch('gallery-tab-changed')"
                            x-bind:data-current="$wire.activeTab === 'download'"
                            @class([
                                'inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-full text-white shadow-sm transition-all hover:scale-105 hover:bg-primary-600 hover:shadow-lg hover:ring-2 hover:ring-primary-500/25 active:scale-95 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-400/60 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-zinc-900',
                                'bg-primary-600' => $activeTab === 'download',
                                'bg-primary-500' => $activeTab !== 'download',
                            ])
                            aria-label="{{ __('Download') }}"
                            x-tooltip="{{ __('Download') }}"
                            data-download-tab
                        >
                            <x-icon name="cloud-arrow-down" class="size-4" />
                        </button>
                    </div>
                @endif
            </div>
        </div>

        <div x-show="$wire.activeTab === 'all'" class="pt-1" data-gallery-panel>
            @if ($this->canUsePeopleFeature && $peoplePanelOpen)
                <div
                    wire:key="people-panel-{{ implode('-', $personIds) }}"
                    class="mt-3"
                >
                    <x-gallery-people
                        :people="$this->people"
                        :$gallery
                        :active-person-ids="$personIds"
                        :can-manage="true"
                        :face-scan-state="$this->faceScanState"
                        :photo-count="$this->filteredPhotoCount"
                    />
                </div>
            @endif

            @if ($this->filteredPhotoCount > 0)
                <div wire:key="all-photos-{{ $this->queryKey }}" class="mt-3">
                    <x-photo-masonry
                        :photos="$this->allPhotos"
                        :$gallery
                        context="owner"
                        html-id-prefix="photo"
                        :view-query="$this->photoQuery->toQuery()"
                    />

                    <x-auto-load-more
                        method="loadMore"
                        :args="['all']"
                        :has-more="$this->filteredPhotoCount > $this->allPhotos->count()"
                    />
                </div>
            @elseif ($favoritesOnly)
                <div class="flex flex-col items-center justify-center py-14" data-filter-empty>
                    <span class="bg-brand-star/10 text-brand-star mb-4 grid size-14 place-items-center rounded-2xl">
                        <x-icon name="heart" class="size-7" />
                    </span>

                    @if ($this->totalFavorites === 0)
                        <x-ts-heading size="lg" level="3">{{ __('No favorites yet') }}</x-ts-heading>
                        <x-ts-text class="mt-2 mb-6 max-w-72 text-center">
                            {{ __('Click the heart on any photo, or add a list of filenames in bulk.') }}
                        </x-ts-text>
                        <x-ts-modal-trigger name="mark-favorites">
                            <x-ts-button variant="primary" icon="heart">{{ __('Add bulk favorites') }}</x-ts-button>
                        </x-ts-modal-trigger>
                    @else
                        <x-ts-heading size="lg" level="3">{{ __('No favorites match these filters') }}</x-ts-heading>
                        <x-ts-text class="mt-2 mb-6 max-w-72 text-center">
                            {{ __('Clear the filters to see every favorited photo.') }}
                        </x-ts-text>
                        <x-ts-button wire:click="clearFilters" variant="primary" icon="x-mark">
                            {{ __('Clear filters') }}
                        </x-ts-button>
                    @endif
                </div>
            @elseif ($personIds !== [])
                <div class="flex flex-col items-center justify-center py-14" data-people-empty>
                    <span class="bg-brand-green/10 text-brand-green mb-4 grid size-14 place-items-center rounded-2xl">
                        <x-icon name="user-group" class="size-7" />
                    </span>
                    <x-ts-heading size="lg" level="3">{{ __('No photos contain all selected people') }}</x-ts-heading>
                    <x-ts-text class="mt-2 mb-6 max-w-80 text-center">
                        {{ __('Clear the selection or pick fewer faces to see more photos.') }}
                    </x-ts-text>
                    <x-ts-button wire:click="clearPersonFilter" variant="primary" icon="x-mark">
                        {{ __('Clear selection') }}
                    </x-ts-button>
                </div>
            @else
                <div class="flex flex-col items-center justify-center py-14" data-filter-empty>
                    <span class="bg-brand-star/10 text-brand-star mb-4 grid size-14 place-items-center rounded-2xl">
                        <x-icon name="funnel" class="size-7" />
                    </span>
                    <x-ts-heading size="lg" level="3">{{ __('No photos match these filters') }}</x-ts-heading>
                    <x-ts-text class="mt-2 mb-6 max-w-72 text-center">
                        {{ __('Try a different filter or clear them to see the whole gallery.') }}
                    </x-ts-text>
                    <x-ts-button wire:click="clearFilters" variant="primary" icon="x-mark">
                        {{ __('Clear filters') }}
                    </x-ts-button>
                </div>
            @endif
        </div>

        @if ($this->totalArchived > 0 && $activeTab === 'archived')
            <div class="pt-1" data-gallery-panel>
                <div class="mb-3 mt-3 flex flex-wrap items-center justify-between gap-3">
                    <x-ts-text class="text-sm">
                        {{ __('Archived photos are hidden from clients and from the gallery download. You can restore them at any time.') }}
                    </x-ts-text>

                    <x-ts-button
                        variant="danger"
                        icon="trash"
                        size="sm"
                        wire:click="requestDeleteArchived"
                        data-delete-archived
                    >
                        {{ __('Delete all archived photos') }}
                    </x-ts-button>
                </div>

                <x-photo-masonry :photos="$this->archivedPhotos" :$gallery context="owner" html-id-prefix="archived" :as-archived="true" />

                <x-auto-load-more
                    method="loadMore"
                    :args="['archived']"
                    :has-more="$this->totalArchived > $this->archivedPhotos->count()"
                />
            </div>
        @endif

        @if ($this->syncEnabled && $activeTab === 'sync')
            <div class="pt-1" data-gallery-panel>
                <div class="mt-3">
                    <x-gallery-sync-panel :$gallery />
                </div>
            </div>
        @endif

        @if ($activeTab === 'download')
            <div class="pt-1" data-gallery-panel>
                <livewire:gallery-download-panel
                    :$gallery
                    :count="$this->totalPhotos"
                    :size="$this->formattedDownloadSize()"
                    :images-count="$this->mediaCounts['images']"
                    :videos-count="$this->mediaCounts['videos']"
                    :pdfs-count="$this->mediaCounts['pdfs']"
                    :selection="$this->downloadSelection"
                    :key="'download-panel-'.$gallery->id"
                />
            </div>
        @endif

        @if ($activeTab === 'manage')
            <div class="pt-1" data-gallery-panel>
                @include('pages.galleries.partials.manage')
            </div>
        @endif
    @else
        <div class="mt-14 flex flex-1 flex-col items-center justify-center pb-32">
            <x-icon name="photo" class="mb-6 size-12 text-zinc-500 dark:text-white/70" />
            <x-ts-heading size="lg" level="2">{{ __('No photos') }}</x-ts-heading>
            <x-ts-subheading class="mb-6 max-w-72 text-center">
                {{ __('We couldn\'t find any photos. Add one to get started.') }}
            </x-ts-subheading>
            <div class="flex flex-wrap justify-center gap-3">
                <x-ts-modal-trigger name="add-photos">
                    <x-ts-button variant="primary" icon="arrow-up-tray">
                        {{ __('Add files') }}
                    </x-ts-button>
                </x-ts-modal-trigger>

                @if ($this->syncEnabled)
                    <x-ts-button :href="$gallery->syncDeepLink()" variant="outline" icon="arrow-path">
                        {{ __('Sync this gallery') }}
                    </x-ts-button>
                @endif
            </div>
        </div>
    @endif
