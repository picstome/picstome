<?php

namespace App\Traits\Gallery;

use App\Models\Gallery;
use App\Models\GalleryPerson;
use App\Services\GalleryFaceScanService;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * Owner-facing People tab state: multi-select face filter, the conditional
 * scan trigger, the rename/merge modal and the analysis summary.
 */
trait ManagesGalleryPeople
{
    use ManagesPersonEditor;

    /** Selected people for the People tab filter (?people[]=1&people[]=2). */
    #[Url(as: 'people')]
    public array $personIds = [];

    /**
     * Normalise incoming ?people[] values before the photo walls are built.
     */
    protected function normalizePeopleFilter(): void
    {
        if (! $this->canUsePeopleFeature) {
            $this->personIds = [];

            if ($this->activeTab === 'people') {
                $this->activeTab = 'all';
            }

            return;
        }

        $this->personIds = $this->validPersonIds($this->personIds);

        if ($this->personIds !== [] && $this->activeTab === 'all') {
            $this->activeTab = 'people';
        }
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    protected function validPersonIds(array $ids): array
    {
        $requested = collect($ids)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($requested->isEmpty()) {
            return [];
        }

        $valid = $this->gallery->people()
            ->whereKey($requested->all())
            ->whereHas('faces', fn ($query) => $query->where('is_ignored', false))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $valid = array_values(array_intersect($requested->all(), $valid));
        sort($valid);

        return $valid;
    }

    #[Computed]
    public function totalPeople(): int
    {
        return $this->people->count();
    }

    /**
     * @return Collection<int, GalleryPerson>
     */
    #[Computed]
    public function selectedPeople(): Collection
    {
        if ($this->personIds === []) {
            return new Collection;
        }

        return $this->people
            ->filter(fn (GalleryPerson $person) => in_array($person->id, $this->personIds, true))
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function faceScanState(): array
    {
        if (! $this->canUsePeopleFeature) {
            return [];
        }

        return app(GalleryFaceScanService::class)->state($this->gallery);
    }

    /**
     * True while there is analysis work left: pending photos, a live claim or
     * faces waiting to be grouped. The scan button is only shown in that case;
     * a finished gallery without new photos has no button to press.
     */
    #[Computed]
    public function facesNeedWork(): bool
    {
        if (! $this->canUsePeopleFeature) {
            return false;
        }

        $state = $this->faceScanState;

        return (int) $state['pending'] > 0
            || (int) $state['processing'] > 0
            || (int) $state['unassigned_faces'] > 0;
    }

    /**
     * Toggle one face in the multi-select filter. The photo grid updates
     * inside the People tab and shows photos containing every selected person.
     */
    public function filterByPerson(int $personId): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        if (! $this->people->contains(fn (GalleryPerson $person) => (int) $person->id === $personId)) {
            return;
        }

        $selected = $this->personIds;

        if (in_array($personId, $selected, true)) {
            $selected = array_values(array_diff($selected, [$personId]));
        } else {
            $selected[] = $personId;
        }

        sort($selected);

        $this->personIds = array_values(array_unique($selected));
        $this->activeTab = 'people';

        if ($this->personIds === []) {
            $this->personIds = [];
        }

        $this->resetPhotoLimits();
    }

    public function clearPersonFilter(): void
    {
        $this->personIds = [];
        $this->resetPhotoLimits();
    }

    public function showPeople(): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $this->activeTab = 'people';
        $this->personIds = [];
        $this->favoritesOnly = false;
        $this->ratingFilter = null;
        $this->resetPhotoLimits();
    }

    protected function personGallery(): Gallery
    {
        return $this->gallery;
    }

    protected function afterPersonEditorMutation(string $action, array $context = []): void
    {
        $this->forgetPhotoCollections();
    }

    public function forgetPeopleComputed(): void
    {
        $this->forgetPersonEditorComputed();
        unset(
            $this->totalPeople,
            $this->selectedPeople,
            $this->faceScanState,
            $this->facesNeedWork,
        );
    }
}
