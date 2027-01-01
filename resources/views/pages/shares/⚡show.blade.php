<?php

use App\Models\FtpAccount;
use App\Models\Gallery;
use App\Models\GalleryPerson;
use App\Models\Photo;
use App\Services\GalleryPeopleService;
use App\Services\GalleryPhotoQuery;
use App\Traits\InteractsWithTallStackModals;
use App\Traits\RevealsGalleryPhoto;
use App\Traits\SummarizesGalleryTabs;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use TallStackUi\Traits\Interactions;

new #[Layout('layouts.guest')] class extends Component
{
    use Interactions;
    use InteractsWithTallStackModals;
    use RevealsGalleryPhoto;
    use SummarizesGalleryTabs;

    public Gallery $gallery;

    public int $allPhotoLimit = GalleryPhotoQuery::PAGE_SIZE;

    /** Required by the shared RevealsGalleryPhoto trait; clients have no Archived view. */
    public int $archivedPhotoLimit = GalleryPhotoQuery::PAGE_SIZE;

    #[Url]
    public $activeTab = 'all';

    /** Selected faces in the client-facing People filter (?people[]=…). */
    #[Url(as: 'people')]
    public array $personIds = [];

    /** Whether the People picker is open above the grid. */
    public bool $peoplePanelOpen = false;

    #[Url(as: 'favorites')]
    public bool $favoritesOnly = false;

    #[Url(as: 'comments')]
    public bool $commentsOnly = false;

    /** Client-side person rename modal state (only when the share allows it). */
    public ?int $renamingPersonId = null;

    public string $renamingPersonName = '';

    /**
     * Whether the photographer is currently routing camera uploads here.
     * The client page only polls for new photos while this is true.
     */
    public bool $remoteMode = false;

    public function mount(Gallery $gallery, string $slug)
    {
        abort_unless($gallery->is_shared, 404);
        abort_if($gallery->slug !== $slug, 404);

        $this->gallery->loadMissing(['coverPhoto.gallery', 'team.owner']);

        // Old bookmarks used dedicated tabs for Favorites, People and
        // Comments. Normalise them to the unified Photos grid filters.
        if ($this->activeTab === 'favorited') {
            $this->activeTab = 'all';
            $this->favoritesOnly = true;
        }

        if ($this->activeTab === 'commented') {
            $this->activeTab = 'all';
            $this->commentsOnly = true;
        }

        if ($this->activeTab === 'people') {
            $this->activeTab = 'all';
            $this->peoplePanelOpen = true;
        }

        if (! in_array($this->activeTab, ['all', 'download'], true)) {
            $this->activeTab = 'all';
        }

        if (! $this->gallery->is_share_selectable) {
            $this->favoritesOnly = false;
        }

        if (! $this->gallery->are_comments_enabled) {
            $this->commentsOnly = false;
        }

        $this->normalizePeopleFilter();
        $this->normalizeShortcutFilters();

        $this->remoteMode = FtpAccount::query()
            ->where('team_id', $gallery->team_id)
            ->where('active', true)
            ->where('active_gallery_id', $gallery->id)
            ->exists();

        $this->revealRequestedPhoto();
    }

    #[Computed]
    public function canUsePeopleFeature(): bool
    {
        return $this->gallery->ownerCanSeePeopleFeature();
    }

    protected function normalizePeopleFilter(): void
    {
        if (! $this->canUsePeopleFeature) {
            $this->personIds = [];
            $this->peoplePanelOpen = false;

            return;
        }

        $valid = $this->people
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $selected = array_values(array_intersect(array_map('intval', $this->personIds), $valid));
        sort($selected);
        $this->personIds = $selected;

        if ($this->personIds !== []) {
            $this->peoplePanelOpen = true;
        }

        if ($this->peoplePanelOpen && $this->people->isEmpty()) {
            $this->peoplePanelOpen = false;
        }
    }

    /**
     * Keep one shortcut active when a legacy or hand-edited URL carries more
     * than one. Priority matches the toolbar order: favorites, comments, people.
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

    public function updatedActiveTab($value): void
    {
        if ($value === 'favorited') {
            $this->activeTab = 'all';
            $this->favoritesOnly = $this->gallery->is_share_selectable;
        } elseif ($value === 'commented') {
            $this->activeTab = 'all';
            $this->commentsOnly = $this->gallery->are_comments_enabled;
        } elseif ($value === 'people') {
            $this->activeTab = 'all';
            $this->peoplePanelOpen = $this->canUsePeopleFeature;
        } elseif (! in_array($value, ['all', 'download'], true)) {
            $this->activeTab = 'all';
        }

        $this->resetPhotoLimits();
    }

    /**
     * Keep legacy callers working; the real views are Photos and Download,
     * while Favorites/People/Comments are filters on Photos.
     */
    public function showTab(string $tab): void
    {
        if (! in_array($tab, ['all', 'people', 'commented', 'favorited', 'download'], true)) {
            return;
        }

        match ($tab) {
            'all' => $this->showAllPhotos(),
            'favorited' => $this->showFavorites(),
            'commented' => $this->showComments(),
            'people' => $this->showPeople(),
            'download' => $this->showFilteredDownload(),
        };
    }

    public function showAllPhotos(): void
    {
        $this->activeTab = 'all';
        $this->favoritesOnly = false;
        $this->commentsOnly = false;
        $this->personIds = [];
        $this->peoplePanelOpen = false;

        $this->resetPhotoLimits();
    }

    /**
     * Filter shortcuts act like exclusive tabs: Favorites, Comments and People
     * replace each other so a public visitor never carries a hidden filter from
     * the previous view. People can still combine several selected faces.
     */
    public function toggleFavorites(): void
    {
        if (! $this->gallery->is_share_selectable) {
            return;
        }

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
        if (! $this->gallery->is_share_selectable) {
            return;
        }

        $this->activeTab = 'all';
        $this->favoritesOnly = true;
        $this->commentsOnly = false;
        $this->personIds = [];
        $this->peoplePanelOpen = false;

        $this->resetPhotoLimits();
    }

    public function toggleComments(): void
    {
        if (! $this->gallery->are_comments_enabled) {
            return;
        }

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
        if (! $this->gallery->are_comments_enabled) {
            return;
        }

        $this->activeTab = 'all';
        $this->favoritesOnly = false;
        $this->commentsOnly = true;
        $this->personIds = [];
        $this->peoplePanelOpen = false;

        $this->resetPhotoLimits();
    }

    public function showPeople(): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $this->activeTab = 'all';
        $this->peoplePanelOpen = true;
        $this->personIds = [];
        $this->favoritesOnly = false;
        $this->commentsOnly = false;

        $this->resetPhotoLimits();
    }

    public function togglePeoplePanel(): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        if ($this->activeTab !== 'all') {
            $this->activeTab = 'all';
            $this->favoritesOnly = false;
            $this->commentsOnly = false;
            $this->personIds = [];
            $this->peoplePanelOpen = true;
        } elseif ($this->peoplePanelOpen) {
            $this->peoplePanelOpen = false;
            $this->personIds = [];
        } else {
            $this->favoritesOnly = false;
            $this->commentsOnly = false;
            $this->personIds = [];
            $this->peoplePanelOpen = true;
        }

        $this->resetPhotoLimits();
    }

    public function clearFilters(): void
    {
        $this->favoritesOnly = false;
        $this->commentsOnly = false;
        $this->personIds = [];
        $this->peoplePanelOpen = false;

        $this->resetPhotoLimits();
    }

    /**
     * Preserve the active filters for the Download panel: with filters this
     * prepares the filtered selection, without them the full gallery.
     */
    public function showFilteredDownload(): void
    {
        $this->activeTab = 'download';
    }

    /**
     * @return Collection<int, GalleryPerson>
     */
    #[Computed]
    public function people(): Collection
    {
        if (! $this->canUsePeopleFeature) {
            return new Collection;
        }

        return app(GalleryPeopleService::class)->peopleForGallery($this->gallery);
    }

    #[Computed]
    public function totalPeople(): int
    {
        return $this->people->count();
    }

    public function filterByPerson(int $personId): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        if (! $this->people->contains(fn (GalleryPerson $person) => (int) $person->id === $personId)) {
            return;
        }

        $selected = array_map('intval', $this->personIds);

        if (in_array($personId, $selected, true)) {
            $selected = array_values(array_diff($selected, [$personId]));
        } else {
            $selected[] = $personId;
        }

        sort($selected);
        $this->personIds = array_values(array_unique($selected));
        $this->activeTab = 'all';
        $this->favoritesOnly = false;
        $this->commentsOnly = false;
        $this->peoplePanelOpen = true;

        $this->resetPhotoLimits();
    }

    public function clearPersonFilter(): void
    {
        $this->personIds = [];
        $this->resetPhotoLimits();
    }

    /**
     * Check against fresh state so unsharing or disabling the switch cuts off
     * rename requests immediately, even on an already-open shared page.
     */
    protected function clientPersonRenameEnabled(): bool
    {
        $gallery = Gallery::query()
            ->with('team.owner')
            ->find($this->gallery->id);

        return $gallery !== null
            && $gallery->is_shared
            && (bool) $gallery->share_clients_can_rename_people
            && $gallery->ownerCanSeePeopleFeature();
    }

    public function openPersonRenamer(int $personId): void
    {
        abort_unless($this->clientPersonRenameEnabled(), 403);

        $person = $this->people->first(fn (GalleryPerson $person) => (int) $person->id === $personId);

        if (! $person || $person->customer_id !== null) {
            return;
        }

        $this->renamingPersonId = (int) $person->id;
        $this->renamingPersonName = (string) ($person->name ?? '');
        $this->resetValidation();
        $this->openModal('rename-person');
    }

    public function closePersonRenamer(): void
    {
        $this->renamingPersonId = null;
        $this->renamingPersonName = '';
        $this->closeModal('rename-person');
    }

    public function saveClientPersonName(): void
    {
        abort_unless($this->clientPersonRenameEnabled(), 403);

        if ($this->renamingPersonId === null) {
            return;
        }

        $this->renamingPersonName = trim($this->renamingPersonName);

        $this->validate([
            'renamingPersonName' => ['required', 'string', 'max:100'],
        ], [
            'renamingPersonName.required' => __('Enter a name.'),
        ]);

        $limiterKey = 'share-person-rename:'.$this->gallery->id.':'.request()->ip();

        if (RateLimiter::tooManyAttempts($limiterKey, 10)) {
            $this->addError(
                'renamingPersonName',
                __('Too many name changes. Try again in :seconds seconds.', [
                    'seconds' => RateLimiter::availableIn($limiterKey),
                ]),
            );

            return;
        }

        RateLimiter::hit($limiterKey, 60);

        $person = $this->gallery->people()
            ->whereKey($this->renamingPersonId)
            ->whereHas('faces', fn ($query) => $query->where('is_ignored', false))
            ->first();

        if (! $person) {
            $this->closePersonRenamer();

            return;
        }

        if ($person->customer_id !== null) {
            $this->addError('renamingPersonName', __('This person is assigned to a client and cannot be renamed here.'));

            return;
        }

        app(GalleryPeopleService::class)->rename($person, $this->renamingPersonName);

        unset($this->people, $this->totalPeople);

        $this->closePersonRenamer();
        $this->toast()->success(__('Person renamed.'))->send();
    }

    #[On('photo-favorited')]
    public function getFavorites(): void
    {
        $this->forgetPhotoCollections();
    }

    public function getCommentedPhotos(): void
    {
        $this->forgetPhotoCollections();
    }

    public function toggleFavorite(Photo $photo): void
    {
        abort_unless($photo->gallery_id === $this->gallery->id, 404);

        abort_unless($this->gallery->is_share_selectable, 403);

        if ($photo->toggleFavoriteAndCheckSelectionLimit()) {
            $this->dispatch('selection-limit-reached');

            $this->gallery->notifyOwnerWhenSelectionLimitReached();
        }

        $this->forgetPhotoCollections();

        $this->dispatch('photo-favorited');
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
            $this->queryKey,
            $this->favoriteIds,
            $this->totalFavorites,
            $this->mediaCounts,
            $this->coverImage,
            $this->people,
            $this->totalPeople,
        );
    }

    protected function resetPhotoLimits(): void
    {
        $this->allPhotoLimit = GalleryPhotoQuery::PAGE_SIZE;

        $this->forgetPhotoCollections();
    }

    /**
     * New camera photos were ingested; reload the grid and cover.
     */
    #[On('gallery-photos-updated')]
    public function refreshPhotos(): void
    {
        $this->gallery->load(['coverPhoto.gallery', 'team']);

        $this->forgetPhotoCollections();
    }

    /**
     * The photographer stopped the live session, so stop polling this page.
     */
    #[On('gallery-remote-mode-ended')]
    public function stopRemoteMode(): void
    {
        $this->remoteMode = false;
    }

    #[Computed]
    public function coverImage()
    {
        if ($this->gallery->coverPhoto && $this->gallery->coverPhoto->isImage()) {
            return $this->gallery->coverPhoto;
        }

        return $this->gallery->firstImage();
    }

    #[Computed]
    public function photoIds(): \Illuminate\Support\Collection
    {
        return $this->gallery->readyPhotoIds();
    }

    #[Computed]
    public function photoQuery(): GalleryPhotoQuery
    {
        return GalleryPhotoQuery::fromArray([
            'favorites' => $this->favoritesOnly && $this->gallery->is_share_selectable,
            'comments' => $this->commentsOnly && $this->gallery->are_comments_enabled,
            'people' => $this->canUsePeopleFeature ? $this->personIds : [],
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

    #[Computed]
    public function queryKey(): string
    {
        return implode('-', [
            $this->favoritesOnly ? 'fav' : 'all',
            $this->commentsOnly ? 'comments' : 'any',
            $this->personIds !== [] ? implode('.', $this->personIds) : 'people-any',
        ]);
    }

    #[Computed]
    public function filteredPhotoIds(): \Illuminate\Support\Collection
    {
        if (! $this->hasActiveFilters) {
            return $this->photoIds;
        }

        return $this->photoQuery->idsFor($this->gallery, 'all')
            ->intersect($this->photoIds)
            ->values();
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

    #[Computed]
    public function favoriteIds(): \Illuminate\Support\Collection
    {
        return $this->gallery->favoritePhotoIds();
    }

    #[Computed]
    public function totalFavorites(): int
    {
        return $this->favoriteIds->count();
    }

    #[Computed]
    public function mediaCounts(): array
    {
        return $this->gallery->mediaCounts();
    }

    public function loadMore(string $tab = 'all'): void
    {
        $this->allPhotoLimit += GalleryPhotoQuery::PAGE_SIZE;

        $this->forgetPhotoCollections();
    }

    protected function revealIds(string $tab): \Illuminate\Support\Collection
    {
        return $this->filteredPhotoIds;
    }
}

?>

<x-slot name="font">{{ $gallery->team->brand_font }}</x-slot>

<x-slot name="watermarkFont">{{ $gallery->team->isTextWatermark() ? $gallery->team->brand_watermark_font : '' }}</x-slot>

<x-slot name="color">{{ $gallery->team->brand_color }}</x-slot>

<x-slot name="fullScreen">{{ true }}</x-slot>

<x-slot name="lockZoom">{{ $gallery->isShareSaveProtected() ? '1' : '' }}</x-slot>

@php
    $heroHasCover = $this->totalPhotos > 0 && $gallery->coverPhoto;
@endphp

<div
    x-data
    x-on:selection-limit-reached.window="$tsui.open.modal('selection-limit')"
    data-gallery-has-cover="{{ $heroHasCover ? 'true' : 'false' }}"
    class="h-full pb-6"
>
    @if ($remoteMode)
        <livewire:gallery-live-watcher
            :$gallery
            :scan-inbox="false"
            :stop-when-remote-mode-ends="true"
            :poll-only-when-visible="true"
            :key="'live-watcher-'.$gallery->id"
        />
    @endif
    <section class="relative">
        @if ($heroHasCover)
            <div class="relative h-[328px] overflow-hidden md:h-[480px]">
                <img
                    src="{{ $this->coverImage?->cover_image_url }}"
                    class="h-full w-full object-cover"
                    style="object-position: {{ $gallery->cover_focal_position ?? '50% 50%' }};"
                    alt=""
                />
            </div>
        @endif

        <div class="mx-auto w-full max-w-5xl px-4 py-8 text-center">
            <a href="{{ route('handle.show', ['handle' => $gallery->team->handle]) }}" class="inline-block">
                <img src="{{ $gallery->team->brand_logo_url }}" class="mx-auto max-h-16 md:max-h-24" />
            </a>

            <x-ts-heading level="1" size="xl" class="mt-4">{{ $gallery->name }}</x-ts-heading>

            <div class="mx-auto mt-3 h-1 w-10 rounded-full bg-(--color-accent)"></div>

            @if ($gallery->share_description)
                <x-ts-subheading class="mt-2">
                    {{ $gallery->share_description }}
                </x-ts-subheading>
            @endif
        </div>
    </section>

    <div
        class="sticky top-0 z-40 bg-white/85 py-3 backdrop-blur-md dark:bg-zinc-900/85"
        data-gallery-menu
        x-data
        x-on:click="
            const y = window.scrollY;
            const menuTop = $el.getBoundingClientRect().top + y;
            const hasCover = document.querySelector('[data-gallery-has-cover]')?.dataset.galleryHasCover === 'true';
            const target = hasCover && y < menuTop ? menuTop : y;
            setTimeout(() => window.scrollTo(0, target), 250);
        "
    >
        <div class="mx-auto flex w-full max-w-7xl flex-wrap items-center justify-center gap-2 px-4 lg:px-8">
            <x-gallery-tabs
                :favorites-count="$this->totalFavorites"
                :selection-limit="$gallery->share_selection_limit"
                :comments-count="$this->totalComments()"
                :show-favorites="$gallery->is_share_selectable"
                :show-people="$this->totalPeople > 0"
                :people-count="$this->totalPeople"
                :show-comments="$gallery->are_comments_enabled"
                :show-download="$gallery->is_share_downloadable"
                :active-tab="$activeTab"
                :favorites-as-filter="true"
                :favorites-filter-active="$favoritesOnly"
                :comments-filter-active="$commentsOnly"
                :people-filter-active="$peoplePanelOpen || $personIds !== []"
                :filters-active="$this->hasActiveFilters"
                variant="pills"
                :centered="true"
            />

            @if ($activeTab === 'all' && $this->hasActiveFilters)
                <x-gallery-filter-bar
                    :all-count="$this->filteredPhotoCount"
                    :all-total="$this->totalPhotos"
                    :has-filters="true"
                    :show-rating="false"
                    :show-sort="false"
                    :downloadable="$gallery->is_share_downloadable"
                    align="center"
                    class="border-zinc-200/80 bg-white/90 dark:border-white/10 dark:bg-zinc-900/85 rounded-2xl border px-2 py-1.5 shadow-sm backdrop-blur-md"
                />
            @endif
        </div>
    </div>
    @if ($this->totalPhotos > 0)
        <div class="mt-8">
            <div x-show="$wire.activeTab === 'all'" class="pt-1" data-gallery-panel>
                @if ($this->canUsePeopleFeature && $peoplePanelOpen)
                    <div
                        wire:key="shared-people-panel-{{ implode('-', $personIds) }}"
                        class="mx-auto mb-3 w-full max-w-7xl px-4 lg:px-8"
                    >
                        <x-gallery-people
                            :people="$this->people"
                            :$gallery
                            :active-person-ids="$personIds"
                            :can-manage="false"
                            :can-rename="$this->canUsePeopleFeature && (bool) $gallery->share_clients_can_rename_people"
                            :photo-count="$this->filteredPhotoCount"
                        />
                    </div>
                @endif

                @if ($this->filteredPhotoCount > 0)
                    <div wire:key="shared-grid-{{ $this->queryKey }}">
                        <x-photo-masonry
                            :photos="$this->allPhotos"
                            :$gallery
                            context="shared"
                            html-id-prefix="photo"
                            :view-query="$this->photoQuery->toQuery()"
                        />

                        <x-auto-load-more
                            method="loadMore"
                            :args="['all']"
                            :has-more="$this->filteredPhotoCount > $this->allPhotos->count()"
                        />
                    </div>
                @elseif ($favoritesOnly && $this->totalFavorites === 0)
                    <div class="mx-auto flex max-w-7xl flex-col items-center justify-center px-4 py-14 lg:px-8" data-filter-empty>
                        <x-ts-text class="max-w-72 text-center">
                            {{ __('No favorites yet. Click on the heart icon to select your favorites.') }}
                        </x-ts-text>
                    </div>
                @elseif ($personIds !== [])
                    <div class="mx-auto flex max-w-7xl flex-col items-center justify-center px-4 py-14 lg:px-8" data-people-empty>
                        <x-ts-heading size="lg" level="3">{{ __('No photos contain all selected people') }}</x-ts-heading>
                        <x-ts-text class="mt-2 mb-6 max-w-80 text-center">
                            {{ __('Clear the selection or pick fewer faces to see more photos.') }}
                        </x-ts-text>
                        <x-ts-button wire:click="clearPersonFilter" variant="primary" icon="x-mark">
                            {{ __('Clear selection') }}
                        </x-ts-button>
                    </div>
                @else
                    <div class="mx-auto flex max-w-7xl flex-col items-center justify-center px-4 py-14 lg:px-8" data-filter-empty>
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

            @if ($gallery->is_share_downloadable && $activeTab === 'download')
                <div class="pt-1" data-gallery-panel>
                    <div class="mx-auto w-full max-w-7xl px-4 lg:px-8">
                        <livewire:gallery-download-panel
                            :$gallery
                            :count="$this->totalPhotos"
                            :size="$this->formattedDownloadSize()"
                            :images-count="$this->mediaCounts['images']"
                            :videos-count="$this->mediaCounts['videos']"
                            :pdfs-count="$this->mediaCounts['pdfs']"
                            :selection="$this->downloadSelection"
                            :shared="true"
                            :key="'download-panel-'.$gallery->id"
                        />
                    </div>
                </div>
            @endif
        </div>
    @else
        <div class="mx-auto mt-14 flex w-full max-w-7xl flex-1 flex-col items-center justify-center px-4 pb-32 lg:px-8">
            <x-icon name="photo" class="mb-6 size-12 text-zinc-500 dark:text-white/70" />
            <x-ts-heading size="lg" level="2">{{ __('No photos') }}</x-ts-heading>
            <x-ts-subheading class="mb-6 max-w-72 text-center">
                {{ __("We couldn't find any photos.") }}
            </x-ts-subheading>
        </div>
    @endif
    @unlesssubscribed($gallery->team)
        <div class="mx-auto mt-10 w-full max-w-7xl px-4 lg:px-8">
            @include('partials.powered-by')
        </div>
    @endsubscribed

    <x-selection-limit-modal :limit="$gallery->share_selection_limit" />

    @if ($this->canUsePeopleFeature && $gallery->share_clients_can_rename_people)
        <x-ts-modal name="rename-person" class="w-full sm:max-w-md">
            <form wire:submit="saveClientPersonName" class="space-y-5" data-client-rename-form>
                <div>
                    <x-ts-heading size="lg">{{ __('Rename person') }}</x-ts-heading>
                    <x-ts-subheading>{{ __('Choose a name for this person.') }}</x-ts-subheading>
                </div>

                <x-ts-input
                    wire:model="renamingPersonName"
                    :label="__('Name')"
                    :placeholder="__('For example, Ana')"
                    maxlength="100"
                    data-client-rename-input
                />
                <x-ts-error name="renamingPersonName" />

                <div class="flex justify-end gap-2">
                    <x-ts-button type="button" variant="subtle" wire:click="closePersonRenamer">
                        {{ __('Cancel') }}
                    </x-ts-button>
                    <x-ts-button type="submit" variant="primary" icon="check" data-client-rename-save>
                        {{ __('Save name') }}
                    </x-ts-button>
                </div>
            </form>
        </x-ts-modal>
    @endif
</div>
@script
    <script>
        @include('partials.photo-masonry-script')

        document.addEventListener('livewire:navigated', () => {
            const hash = window.location.hash;
            if (hash) {
                setTimeout(() => {
                    const element = document.querySelector(hash);
                    if (! element) {
                        return;
                    }

                    const rect = element.getBoundingClientRect();
                    const isVisible = rect.top >= 0 && rect.bottom <= window.innerHeight;

                    if (! isVisible) {
                        element.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                }, 500);
            }
        });
    </script>
@endscript
