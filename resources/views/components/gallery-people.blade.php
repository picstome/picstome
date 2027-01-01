@props([
    'people',
    'gallery',
    'activePersonIds' => [],
    'canManage' => false,
    'canRename' => false,
    'faceScanState' => null,
    'photoCount' => null,
])

{{--
    People tab panel. Owners only see the scan trigger while there is pending,
    ungrouped or processing work; clients never see scan or edit controls.
    The selected faces are ANDed by GalleryPhotoQuery to filter the photo grid
    rendered right below this component in the People tab.
--}}

@php
    $hasPeople = $people->isNotEmpty();
    $searchablePeople = $people
        ->map(fn ($person) => [
            'id' => (int) $person->id,
            'label' => $person->displayName(),
        ])
        ->values()
        ->all();
    $failedCount = (int) ($faceScanState['failed'] ?? 0);
    $doneCount = (int) ($faceScanState['done'] ?? 0);
    $pendingCount = (int) ($faceScanState['pending'] ?? 0);
    $processingCount = (int) ($faceScanState['processing'] ?? 0);
    $unassignedCount = (int) ($faceScanState['unassigned_faces'] ?? 0);
    $totalCount = (int) ($faceScanState['total'] ?? 0);
    $needsWork = $canManage && ($pendingCount > 0 || $processingCount > 0 || $unassignedCount > 0);
    $activeIds = array_map('intval', $activePersonIds);
    $selectedPeople = $activeIds === []
        ? collect()
        : $people->filter(fn ($person) => in_array((int) $person->id, $activeIds, true))->values();
    $selectedNames = $selectedPeople->map(fn ($person) => $person->displayName())->implode(', ');
    $selectedPhotoCount = $selectedNames === '' || $photoCount === null ? null : (int) $photoCount;

    if ($pendingCount === 1 && $doneCount > 0) {
        $scanButtonLabel = __('Analyze 1 new photo');
    } elseif ($pendingCount > 0 && $doneCount > 0) {
        $scanButtonLabel = __('Analyze :count new photos', ['count' => $pendingCount]);
    } elseif ($pendingCount > 0) {
        $scanButtonLabel = __('Detect people');
    } else {
        $scanButtonLabel = __('Continue analysis');
    }
@endphp

<section
    id="gallery-people"
    data-gallery-people
    x-data="{
        peopleQuery: '',
        peopleLimit: 12,
        people: @js($searchablePeople),
        get normalizedPeopleQuery() {
            return this.peopleQuery.trim().toLocaleLowerCase()
        },
        get filteredPeopleIds() {
            const query = this.normalizedPeopleQuery
            const matches = query === ''
                ? this.people
                : this.people.filter((person) => person.label.toLocaleLowerCase().includes(query))

            return matches.slice(0, this.peopleLimit).map((person) => person.id)
        },
        get peopleMatchCount() {
            const query = this.normalizedPeopleQuery

            return query === ''
                ? this.people.length
                : this.people.filter((person) => person.label.toLocaleLowerCase().includes(query)).length
        },
        get hasMorePeople() {
            return this.peopleMatchCount > this.peopleLimit
        },
        get remainingPeople() {
            return Math.max(0, this.peopleMatchCount - this.peopleLimit)
        },
        personVisible(id) {
            return this.filteredPeopleIds.includes(id)
        },
        loadMorePeople() {
            this.peopleLimit += 12
        },
    }"
    x-init="$watch('peopleQuery', () => peopleLimit = 12)"
    class="border-brand-green/10 dark:border-white/10 mt-2 min-w-0 overflow-hidden rounded-2xl border bg-white/70 p-3 shadow-sm dark:bg-white/5"
>
    <div class="flex min-w-0 flex-wrap items-start justify-between gap-3">
        <div class="flex min-w-0 flex-1 items-start gap-2.5">
            <span class="bg-brand-green/10 text-brand-green dark:bg-brand-sage/10 dark:text-brand-sage grid size-9 shrink-0 place-items-center rounded-full">
                <x-icon name="user-group" class="size-5" />
            </span>
            <div class="min-w-0 flex-1">
                <h2 class="text-sm font-semibold text-zinc-900 dark:text-white">{{ __('People') }}</h2>
                <p class="text-xs leading-5 break-words text-zinc-500 dark:text-zinc-400" data-people-summary>
                    @if ($selectedNames !== '' && $selectedPhotoCount !== null)
                        <span data-people-result-count="{{ $selectedPhotoCount }}">
                            {{ $selectedPhotoCount === 1
                                ? __(':count photo found with: :names', ['count' => $selectedPhotoCount, 'names' => $selectedNames])
                                : __(':count photos found with: :names', ['count' => $selectedPhotoCount, 'names' => $selectedNames]) }}
                        </span>
                    @elseif ($selectedNames !== '')
                        {{ __('Showing photos with: :names', ['names' => $selectedNames]) }}
                    @elseif ($hasPeople)
                        {{ $canManage
                            ? __('Choose one or more faces to filter photos. Only photos with all selected people are shown.')
                            : __('Choose one or more faces to see their photos.') }}
                    @else
                        {{ __('Detect faces and group them by person to filter photos.') }}
                    @endif
                </p>
            </div>
        </div>

        @if ($needsWork)
            <button
                type="button"
                class="bg-brand-green hover:bg-brand-green-deep inline-flex items-center gap-2 rounded-lg px-3 py-2 text-xs font-semibold text-white shadow-sm transition disabled:cursor-not-allowed disabled:opacity-50"
                x-bind:disabled="Boolean($store.uploads.hasPendingUploads || ($store.uploads.faceScanBusy && String($store.uploads.faceScanGalleryId) !== '{{ $gallery->id }}'))"
                x-on:click="window.loadPicstomeFaces({{ $gallery->id }}, @js($gallery->name))"
                data-test="detect-people-button"
            >
                <x-icon name="sparkles" class="size-4" />
                <span
                    x-text="$store.uploads.faceScanBusy && String($store.uploads.faceScanGalleryId) === '{{ $gallery->id }}' ? @js(__('View analysis')) : @js($scanButtonLabel)"
                >{{ $scanButtonLabel }}</span>
            </button>
        @endif
    </div>

    @if ($canManage && $failedCount > 0)
        <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">
            <span>{{ __(':count photos could not be analyzed.', ['count' => $failedCount]) }}</span>
            <button
                type="button"
                class="font-semibold underline disabled:cursor-not-allowed disabled:opacity-50"
                x-bind:disabled="$store.uploads.hasPendingUploads"
                x-on:click="window.retryPicstomeFaces({{ $gallery->id }}, @js($gallery->name))"
                data-test="retry-failed-faces"
            >
                {{ __('Retry failed') }}
            </button>
        </div>
    @endif

    @if ($hasPeople)
        <div class="relative mt-3 max-w-xs">
            <span class="sr-only">{{ __('Search people') }}</span>
            <x-icon name="magnifying-glass" class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-zinc-400" />
            <input
                type="search"
                x-model.debounce.150ms="peopleQuery"
                placeholder="{{ __('Search people') }}"
                autocomplete="off"
                class="h-8 w-full rounded-full border border-zinc-200/80 bg-white/80 pr-8 pl-8 text-xs text-zinc-700 placeholder:text-zinc-400 focus:border-brand-green focus:ring-2 focus:ring-brand-green/20 focus:outline-none dark:border-white/10 dark:bg-white/5 dark:text-zinc-200 dark:placeholder:text-zinc-500"
                data-people-search
            />
            <button
                type="button"
                x-cloak
                x-show="peopleQuery !== ''"
                x-on:click="peopleQuery = ''"
                class="absolute top-1/2 right-2 grid size-4 -translate-y-1/2 place-items-center rounded-full text-zinc-400 hover:text-zinc-700 dark:hover:text-white"
                aria-label="{{ __('Clear search') }}"
                data-people-search-clear
            >
                <x-icon name="x-mark" class="size-3.5" />
            </button>
        </div>
        <p
            x-cloak
            x-show="peopleQuery.trim() !== '' && peopleMatchCount === 0"
            class="mt-3 text-xs text-zinc-500 dark:text-zinc-400"
            data-people-search-empty
        >
            {{ __('No people match your search.') }}
        </p>

        @include('components.gallery-people-strip', [
            'people' => $people,
            'activePersonIds' => $activeIds,
            'canManage' => $canManage,
            'canRename' => $canRename,
        ])
    @elseif ($canManage && ! $needsWork && $pendingCount === 0 && $processingCount === 0 && $unassignedCount === 0)
        <p class="mt-3 text-xs text-zinc-500 dark:text-zinc-400" data-test="no-faces-found">
            @if ($totalCount === 0)
                {{ __('This gallery has no photos to analyze.') }}
            @elseif ($doneCount > 0 && $failedCount === 0)
                {{ __(':count photos analyzed, but no faces were found.', ['count' => $doneCount]) }}
            @elseif ($failedCount > 0)
                {{ __('No faces were found in the photos that could be analyzed.') }}
            @endif
        </p>
    @endif
</section>
