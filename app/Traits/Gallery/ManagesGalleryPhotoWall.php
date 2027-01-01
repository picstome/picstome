<?php

namespace App\Traits\Gallery;

use App\Services\GalleryPhotoQuery;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * Owner photo wall: filters, sorting, paging and computed collections.
 *
 * Favorites, people, comments and rating are combinable filters on one
 * shared grid. Archived, Sync and Download remain separate views.
 */
trait ManagesGalleryPhotoWall
{
    #[Url(as: 'favorites')]
    public bool $favoritesOnly = false;

    #[Url(as: 'comments')]
    public bool $commentsOnly = false;

    #[On('photo-favorited')]
    public function getFavorites(): void
    {
        $this->forgetPhotoCollections();
    }

    public function getCommentedPhotos(): void
    {
        $this->forgetPhotoCollections();
    }

    /**
     * Normalise legacy tab values assigned directly to the property (for
     * example by an old link or client-side state update).
     */
    public function updatedActiveTab($value): void
    {
        if ($value === 'favorited') {
            $this->activeTab = 'all';
            $this->favoritesOnly = true;
            $this->commentsOnly = false;
            $this->personIds = [];
            $this->peoplePanelOpen = false;
        } elseif ($value === 'commented') {
            $this->activeTab = 'all';
            $this->commentsOnly = true;
            $this->favoritesOnly = false;
            $this->personIds = [];
            $this->peoplePanelOpen = false;
        } elseif ($value === 'people') {
            $this->activeTab = 'all';
            $this->favoritesOnly = false;
            $this->commentsOnly = false;
            $this->personIds = [];
            $this->peoplePanelOpen = $this->canUsePeopleFeature;
        } elseif ($value === 'sync' && ! $this->syncEnabled) {
            $this->activeTab = 'all';
        } elseif (! in_array($value, ['all', 'archived', 'sync', 'download', 'manage'], true)) {
            $this->activeTab = 'all';
        }

        $this->resetPhotoLimits();
    }

    /**
     * Filtering and sorting always restarts paging: the old 120/180 windows
     * belong to the previous list and would leak photos that no longer match.
     */
    public function updated(string $property): void
    {
        if (in_array($property, [
            'ratingFilter',
            'favoritesOnly',
            'commentsOnly',
            'personIds',
            'sortField',
            'sortDirection',
        ], true)) {
            $this->resetPhotoLimits();
        }

        if (str_starts_with($property, 'shareForm.')) {
            $this->autosaveShareOptions();
        }

        if (in_array($property, ['form.name', 'form.photoshoot_id', 'form.expirationDate'], true)) {
            $this->autosaveGalleryDetails();
        }
    }

    /**
     * Clicking a star filters the wall to exactly that rating; clicking the
     * active star clears the filter.
     */
    public function filterByRating(int $rating): void
    {
        $this->ratingFilter = $this->ratingFilter === $rating ? null : max(1, min(5, $rating));

        $this->resetPhotoLimits();
    }

    public function clearRatingFilter(): void
    {
        $this->ratingFilter = null;

        $this->resetPhotoLimits();
    }

    /**
     * Filter shortcuts (Favorites, Comments, People) behave like exclusive
     * tabs: opening one replaces the previous shortcut. Rating remains a
     * separate owner-only filter that can refine the active shortcut.
     */
    public function toggleFavorites(): void
    {
        $this->activeTab = 'all';

        if ($this->favoritesOnly) {
            $this->favoritesOnly = false;
        } else {
            $this->favoritesOnly = true;
            $this->commentsOnly = false;
            $this->personIds = [];
            $this->peoplePanelOpen = false;
        }

        $this->resetPhotoLimits();
    }

    public function showFavorites(): void
    {
        $this->activeTab = 'all';
        $this->favoritesOnly = true;
        $this->commentsOnly = false;
        $this->personIds = [];
        $this->peoplePanelOpen = false;

        $this->resetPhotoLimits();
    }

    public function toggleComments(): void
    {
        $this->activeTab = 'all';

        if ($this->commentsOnly) {
            $this->commentsOnly = false;
        } else {
            $this->commentsOnly = true;
            $this->favoritesOnly = false;
            $this->personIds = [];
            $this->peoplePanelOpen = false;
        }

        $this->resetPhotoLimits();
    }

    public function showComments(): void
    {
        $this->activeTab = 'all';
        $this->favoritesOnly = false;
        $this->ratingFilter = null;
        $this->personIds = [];
        $this->peoplePanelOpen = false;
        $this->commentsOnly = true;

        $this->resetPhotoLimits();
    }

    public function showAllPhotos(): void
    {
        $this->activeTab = 'all';
        $this->favoritesOnly = false;
        $this->commentsOnly = false;
        $this->ratingFilter = null;
        $this->personIds = [];
        $this->peoplePanelOpen = false;

        $this->resetPhotoLimits();
    }

    /**
     * Switch between the real views. Legacy filter-tab values are normalised
     * to the unified Photos grid so old bookmarks keep working.
     */
    public function showTab(string $tab): void
    {
        if (! in_array($tab, ['all', 'people', 'commented', 'favorited', 'archived', 'sync', 'download', 'manage'], true)) {
            return;
        }

        if ($tab === 'people' && ! $this->canUsePeopleFeature) {
            $this->activeTab = 'all';

            return;
        }

        if ($tab === 'sync' && ! $this->syncEnabled) {
            $this->activeTab = 'all';

            return;
        }

        match ($tab) {
            'all' => $this->showAllPhotos(),
            'people' => $this->showPeople(),
            'commented' => $this->showComments(),
            'favorited' => $this->showFavorites(),
            'archived' => $this->showArchivedView(),
            'sync' => $this->showSyncView(),
            'download' => $this->showFilteredDownload(),
            'manage' => $this->openManage($this->manageSection),
        };
    }

    protected function showArchivedView(): void
    {
        $this->activeTab = 'archived';
        $this->favoritesOnly = false;
        $this->commentsOnly = false;
        $this->ratingFilter = null;
        $this->personIds = [];
        $this->peoplePanelOpen = false;

        $this->resetPhotoLimits();
    }

    protected function showSyncView(): void
    {
        $this->activeTab = 'sync';
        $this->favoritesOnly = false;
        $this->commentsOnly = false;
        $this->ratingFilter = null;
        $this->personIds = [];
        $this->peoplePanelOpen = false;

        $this->resetPhotoLimits();
    }

    /**
     * Preserve the active filters so the Download tab can prepare a ZIP for
     * the exact grid selection. With no filters this is the full gallery.
     */
    public function showFilteredDownload(): void
    {
        $this->activeTab = 'download';
    }

    public function clearFilters(): void
    {
        $this->ratingFilter = null;
        $this->favoritesOnly = false;
        $this->commentsOnly = false;
        $this->personIds = [];
        $this->peoplePanelOpen = false;

        $this->resetPhotoLimits();
    }

    /**
     * Keep only one shortcut filter when a legacy or hand-edited URL carries
     * more than one. Priority matches the tab order: favorites, comments, people.
     */
    protected function normalizeShortcutFilters(): void
    {
        if ($this->favoritesOnly) {
            $this->commentsOnly = false;
            $this->personIds = [];
            $this->peoplePanelOpen = false;
        } elseif ($this->commentsOnly) {
            $this->personIds = [];
            $this->peoplePanelOpen = false;
        }
    }

    /**
     * Picking a field opens it in its natural direction (newest/highest first,
     * names A-Z). The arrow next to it flips it afterwards.
     */
    public function sortBy(string $field): void
    {
        if (! in_array($field, GalleryPhotoQuery::SORTS, true)) {
            return;
        }

        $this->sortField = $field;
        $this->sortDirection = GalleryPhotoQuery::defaultDirection($field);

        $this->resetPhotoLimits();
    }

    public function toggleSortDirection(): void
    {
        $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';

        $this->resetPhotoLimits();
    }

    protected function resetPhotoLimits(): void
    {
        $this->allPhotoLimit = GalleryPhotoQuery::PAGE_SIZE;
        $this->archivedPhotoLimit = GalleryPhotoQuery::PAGE_SIZE;

        $this->forgetPhotoCollections();
    }

    protected function forgetPhotoCollections(): void
    {
        unset(
            $this->photoIds,
            $this->photoQuery,
            $this->filteredPhotoIds,
            $this->filteredPhotoCount,
            $this->allPhotos,
            $this->hasActiveFilters,
            $this->downloadSelection,
            $this->favoriteIds,
            $this->totalFavorites,
            $this->favoriteNames,
            $this->archivedIds,
            $this->archivedPhotos,
            $this->totalArchived,
            $this->mediaCounts,
            $this->people,
            $this->totalPeople,
            $this->selectedPeople,
            $this->faceScanState,
            $this->facesNeedWork,
            $this->totalRated,
        );

        $this->fallBackFromEmptyArchivedTab();
    }

    /**
     * The Archived view is rendered only while at least one photo is archived.
     * Restoring the last one hides the view, so the grid must fall back to
     * Photos instead of rendering an empty screen.
     */
    protected function fallBackFromEmptyArchivedTab(): void
    {
        if ($this->activeTab === 'archived' && $this->archivedIds->isEmpty()) {
            $this->activeTab = 'all';
        }
    }

    #[Computed]
    public function photoIds(): Collection
    {
        return $this->gallery->photoIds();
    }

    #[Computed]
    public function photoQuery(): GalleryPhotoQuery
    {
        return GalleryPhotoQuery::fromArray([
            'rating' => $this->ratingFilter,
            'favorites' => $this->favoritesOnly,
            'comments' => $this->commentsOnly,
            'people' => $this->personIds,
            'sort' => $this->sortField,
            'direction' => $this->sortDirection,
        ]);
    }

    #[Computed]
    public function hasActiveFilters(): bool
    {
        return $this->photoQuery->hasFilters();
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function downloadSelection(): array
    {
        return $this->photoQuery->downloadCriteria();
    }

    /**
     * Stable key for the masonry wrapper. Changing a filter or sort must
     * rebuild the wall (and its Alpine positioning), while rating or hearting
     * a tile must not.
     */
    #[Computed]
    public function queryKey(): string
    {
        return implode('-', [
            $this->ratingFilter ?? 'any',
            $this->favoritesOnly ? 'fav' : 'all',
            $this->commentsOnly ? 'comments' : 'any',
            $this->personIds !== [] ? implode('.', $this->personIds) : 'people-any',
            $this->sortField,
            $this->sortDirection,
        ]);
    }

    /**
     * Ordered ids for the Photos grid after all active filters.
     *
     * @return Collection<int, int>
     */
    #[Computed]
    public function filteredPhotoIds(): Collection
    {
        if (
            $this->ratingFilter === null
            && ! $this->favoritesOnly
            && ! $this->commentsOnly
            && $this->personIds === []
            && $this->sortField === 'name'
            && $this->sortDirection === 'asc'
        ) {
            return $this->photoIds;
        }

        return $this->photoQuery->idsFor($this->gallery, 'all');
    }

    #[Computed]
    public function filteredPhotoCount(): int
    {
        return $this->filteredPhotoIds->count();
    }

    #[Computed]
    public function allPhotos()
    {
        return $this->gallery->photosInOrder($this->filteredPhotoIds->take($this->allPhotoLimit));
    }

    #[Computed]
    public function totalPhotos(): int
    {
        return $this->photoIds->count();
    }

    /**
     * Gallery-wide rated count for the header summary. Unfiltered on purpose:
     * it answers "how much of this shoot did I already cull?".
     */
    #[Computed]
    public function syncEnabled(): bool
    {
        return (bool) Auth::user()?->canSeeSyncFeature();
    }

    #[Computed]
    public function totalRated(): int
    {
        return $this->gallery->ratedPhotoCount();
    }

    #[Computed]
    public function favoriteIds(): Collection
    {
        return $this->gallery->favoritePhotoIds();
    }

    #[Computed]
    public function totalFavorites(): int
    {
        return $this->favoriteIds->count();
    }

    #[Computed]
    public function favoriteNames(): Collection
    {
        $names = $this->gallery->photos()
            ->whereKey($this->favoriteIds)
            ->pluck('name', 'id');

        return $this->favoriteIds
            ->map(fn ($id) => $names[$id] ?? null)
            ->filter()
            ->values();
    }

    #[Computed]
    public function mediaCounts(): array
    {
        return $this->gallery->mediaCounts();
    }

    /**
     * Archived photo ids, naturally sorted. Owner-only list: archived photos
     * never reach the public gallery, the favorites or the client ZIP.
     *
     * @return Collection<int, int>
     */
    #[Computed]
    public function archivedIds(): Collection
    {
        return $this->gallery->archivedPhotoIds();
    }

    #[Computed]
    public function archivedPhotos()
    {
        return $this->gallery->photosInOrder($this->archivedIds->take($this->archivedPhotoLimit));
    }

    #[Computed]
    public function totalArchived(): int
    {
        return $this->archivedIds->count();
    }

    public function loadMore(string $tab = 'all'): void
    {
        if ($tab === 'archived') {
            $this->archivedPhotoLimit += GalleryPhotoQuery::PAGE_SIZE;
        } else {
            $this->allPhotoLimit += GalleryPhotoQuery::PAGE_SIZE;
        }

        $this->forgetPhotoCollections();
    }

    /**
     * Re-render the grid after the live watcher detects a change.
     */
    #[On('gallery-photos-updated')]
    public function refreshPhotos(): void
    {
        $this->forgetPhotoCollections();
        $this->gallery->load(['coverPhoto', 'team']);
    }
}
