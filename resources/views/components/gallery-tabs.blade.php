{{--
    Gallery views and filters shared by the owner and public shared gallery.

    Photos is the single photo grid. Favorites, People and Comments are filter
    toggles on that same grid and can be combined with rating.
    Archived, Sync and Download remain separate views because they change the
    content scope or task.

    On smaller screens the labels collapse to icons so the toolbar fits; owner
    underline tabs collapse below 1450px because they carry more views and
    share the row with filter actions, while the shared pills only do so on
    mobile. The full label stays available through aria-label/title.
    data-current reflects the active state so Alpine and the browser tests wait
    for hydration before clicking.
--}}

@props([
    'favoritesCount' => 0,
    'selectionLimit' => null,
    'commentsCount' => 0,
    'archivedCount' => 0,
    'showFavorites' => true,
    'showPeople' => false,
    'peopleCount' => 0,
    'showComments' => true,
    'showSync' => false,
    'downloadUrl' => null,
    'showDownload' => false,
    'showExport' => false,
    'exportModal' => 'favorite-list',
    'variant' => 'underline',
    'centered' => false,
    'activeTab' => 'all',
    'favoritesAsFilter' => true,
    'favoritesFilterActive' => false,
    'commentsFilterActive' => false,
    'peopleFilterActive' => false,
    'filtersActive' => false,
    'manageActive' => false,
    'bordered' => true,
])

@php
    $favoritesLabel = $selectionLimit
        ? __('Favorites (:selected/:limit)', [
            'selected' => $favoritesCount,
            'limit' => $selectionLimit,
        ])
        : __('Favorites (:selected)', ['selected' => $favoritesCount]);

    $peopleLabel = $peopleCount > 0
        ? __('People (:count)', ['count' => $peopleCount])
        : __('People');

    $commentsLabel = $commentsCount > 0
        ? __('Comments (:count)', ['count' => $commentsCount])
        : __('Comments');

    $archivedLabel = __('Archived (:count)', ['count' => $archivedCount]);

    if ($variant === 'pills') {
        $labelClass = 'max-sm:sr-only';
        $tabClass = 'inline-flex items-center gap-2 whitespace-nowrap rounded-xl px-3.5 py-2 text-sm font-medium cursor-pointer transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-400/60 focus-visible:ring-offset-2 data-[current=true]:bg-primary-500 data-[current=true]:text-white data-[current=true]:shadow-sm dark:focus-visible:ring-offset-zinc-900';
        $inactiveClass = ' text-zinc-600 hover:bg-zinc-100 hover:text-zinc-900 dark:text-zinc-300 dark:hover:bg-white/10 dark:hover:text-white';
        $activeClass = ' bg-primary-500 text-white shadow-sm';
        $downloadClass = $tabClass;
    } else {
        $labelClass = 'max-[1449px]:sr-only';
        $tabClass = 'inline-flex shrink-0 items-center gap-2 whitespace-nowrap border-b-2 border-transparent px-2 py-2 text-sm font-medium cursor-pointer transition hover:text-zinc-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-green/40 focus-visible:ring-offset-2 data-[current=true]:border-brand-green data-[current=true]:text-brand-green sm:px-2.5 dark:hover:text-white dark:focus-visible:ring-offset-zinc-900 dark:data-[current=true]:border-brand-sage dark:data-[current=true]:text-brand-sage';
        $inactiveClass = ' text-zinc-500 dark:text-zinc-400';
        $activeClass = ' border-brand-green text-brand-green dark:border-brand-sage dark:text-brand-sage';
        $downloadClass = 'inline-flex shrink-0 items-center justify-center rounded-lg bg-primary-500 px-2.5 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-primary-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-400/60 focus-visible:ring-offset-2 data-[current=true]:bg-primary-600 dark:focus-visible:ring-offset-zinc-900';
    }

    $tabClassFor = fn (string $tab, ?bool $active = null): string => $tabClass.(($active ?? ($activeTab === $tab)) ? $activeClass : $inactiveClass);
@endphp

<nav
    class="{{ $variant === 'pills' ? 'border-zinc-200/80 bg-white/90 dark:border-white/10 dark:bg-zinc-900/85 inline-flex max-w-full flex-wrap items-center justify-center gap-1 rounded-2xl border p-1.5 shadow-sm backdrop-blur-md' : 'flex items-center gap-0.5 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden sm:gap-1 '.($bordered ? 'border-b border-zinc-800/10 dark:border-white/20' : '') }} {{ $centered ? 'justify-center' : '' }}"
    role="tablist"
>
    <button
        type="button"
        @click="
            $wire.showAllPhotos().then(() => {
                const url = new URL(window.location.href);
                url.searchParams.delete('photo');
                url.hash = '';
                window.history.replaceState(window.history.state, '', url);
            });
            $dispatch('gallery-tab-changed');
            $el.setAttribute('data-tooltip-disabled', 'true'); setTimeout(() => $el.removeAttribute('data-tooltip-disabled'), 300);
        "
        x-bind:data-current="$wire.activeTab === 'all' && ! $wire.favoritesOnly && ! $wire.commentsOnly && ! $wire.peoplePanelOpen && $wire.personIds.length === 0 && ($wire.ratingFilter ?? null) === null"
        class="{{ $tabClassFor('all', $activeTab === 'all' && ! $filtersActive && ! $peopleFilterActive) }}"
        aria-label="{{ __('Photos') }}"
        x-tooltip="{{ __('Photos') }}"
        data-photos-tab
    >
        <x-icon name="camera" class="size-5 shrink-0" />
        <span class="{{ $labelClass }}">{{ __('Photos') }}</span>
    </button>

    {{-- Owner only: the archived view only exists when something is archived. --}}
    @if ($archivedCount > 0)
        <button
            type="button"
            @click="$wire.showTab('archived'); $dispatch('gallery-tab-changed'); $el.setAttribute('data-tooltip-disabled', 'true'); setTimeout(() => $el.removeAttribute('data-tooltip-disabled'), 300);"
            x-bind:data-current="$wire.activeTab === 'archived'"
            class="{{ $tabClassFor('archived') }}"
            aria-label="{{ $archivedLabel }}"
            x-tooltip="{{ $archivedLabel }}"
            data-archived-tab
        >
            <x-icon name="archive-box" class="size-5 shrink-0" />
            <span class="{{ $labelClass }}">{{ $archivedLabel }}</span>
        </button>
    @endif

    @if ($showFavorites)
        <button
            type="button"
            @click="$wire.toggleFavorites(); $dispatch('gallery-tab-changed'); $el.setAttribute('data-tooltip-disabled', 'true'); setTimeout(() => $el.removeAttribute('data-tooltip-disabled'), 300);"
            x-bind:data-current="$wire.activeTab === 'all' && $wire.favoritesOnly"
            class="{{ $tabClassFor('favorited', $favoritesFilterActive) }}"
            aria-label="{{ $favoritesLabel }}"
            x-tooltip="{{ $favoritesLabel }}"
            data-favorites-tab
        >
            <x-icon name="heart" class="size-5 shrink-0" />
            <span class="{{ $labelClass }}">{{ $favoritesLabel }}</span>
        </button>

        @if ($showExport)
            <x-ts-modal-trigger :name="$exportModal">
                <button
                    type="button"
                    x-tooltip="{{ __('Export favorites') }}"
                    aria-label="{{ __('Export favorites') }}"
                    class="ms-0.5 inline-flex size-9 shrink-0 items-center justify-center rounded-full text-zinc-500 transition hover:bg-zinc-100 hover:text-zinc-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-green/50 dark:text-zinc-400 dark:hover:bg-white/10 dark:hover:text-white"
                    data-export-favorites
                >
                    <x-icon name="arrow-down-tray" class="size-4" />
                </button>
            </x-ts-modal-trigger>
        @endif
    @endif

    @if ($showPeople)
        <button
            type="button"
            @click="$wire.togglePeoplePanel(); $dispatch('gallery-tab-changed'); $el.setAttribute('data-tooltip-disabled', 'true'); setTimeout(() => $el.removeAttribute('data-tooltip-disabled'), 300);"
            x-bind:data-current="$wire.activeTab === 'all' && ($wire.peoplePanelOpen || $wire.personIds.length > 0)"
            class="{{ $tabClassFor('people', $peopleFilterActive) }}"
            aria-label="{{ $peopleLabel }}"
            x-tooltip="{{ $peopleLabel }}"
            data-people-tab
        >
            <x-icon name="user-group" class="size-5 shrink-0" />
            <span class="{{ $labelClass }}">{{ $peopleLabel }}</span>
        </button>
    @endif

    @if ($showComments)
        <button
            type="button"
            @click="$wire.toggleComments(); $dispatch('gallery-tab-changed'); $el.setAttribute('data-tooltip-disabled', 'true'); setTimeout(() => $el.removeAttribute('data-tooltip-disabled'), 300);"
            x-bind:data-current="$wire.activeTab === 'all' && $wire.commentsOnly"
            class="{{ $tabClassFor('commented', $commentsFilterActive) }}"
            aria-label="{{ $commentsLabel }}"
            x-tooltip="{{ $commentsLabel }}"
            data-comments-tab
        >
            <x-icon name="envelope" class="size-5 shrink-0" />
            <span class="{{ $labelClass }}">{{ $commentsLabel }}</span>
        </button>
    @endif

    @if ($manageActive)
        <button
            type="button"
            @click="$wire.setManageSection($wire.manageSection); $el.setAttribute('data-tooltip-disabled', 'true'); setTimeout(() => $el.removeAttribute('data-tooltip-disabled'), 300);"
            x-bind:data-current="$wire.activeTab === 'manage'"
            class="{{ $tabClassFor('manage', true) }}"
            aria-label="{{ __('Manage gallery') }}"
            x-tooltip="{{ __('Manage gallery') }}"
            data-manage-tab
        >
            <x-icon name="cog-6-tooth" class="size-5 shrink-0" />
            <span class="{{ $labelClass }}">{{ __('Manage') }}</span>
        </button>
    @endif

    @if ($showSync)
        <button
            type="button"
            @click="$wire.showTab('sync'); $dispatch('gallery-tab-changed'); $el.setAttribute('data-tooltip-disabled', 'true'); setTimeout(() => $el.removeAttribute('data-tooltip-disabled'), 300);"
            x-bind:data-current="$wire.activeTab === 'sync'"
            class="{{ $tabClassFor('sync') }}"
            aria-label="{{ __('Sync') }}"
            x-tooltip="{{ __('Sync') }}"
            data-sync-tab
        >
            <x-icon name="arrow-path" class="size-5 shrink-0" />
        </button>
    @endif

    @if ($showDownload || $downloadUrl)
        <button
            type="button"
            @click="$wire.showTab('download'); $dispatch('gallery-tab-changed'); $el.setAttribute('data-tooltip-disabled', 'true'); setTimeout(() => $el.removeAttribute('data-tooltip-disabled'), 300);"
            x-bind:data-current="$wire.activeTab === 'download'"
            class="{{ $variant === 'pills' ? $tabClassFor('download') : $downloadClass }}"
            aria-label="{{ __('Download') }}"
            x-tooltip="{{ __('Download') }}"
            data-download-tab
        >
            <x-icon name="cloud-arrow-down" class="size-5 shrink-0" />
            @if ($variant === 'pills')
                <span class="max-sm:sr-only">{{ __('Download') }}</span>
            @endif
        </button>
    @endif
</nav>
