<?php

namespace App\Traits\Gallery;

use App\Models\GalleryPerson;
use App\Services\GalleryFaceScanService;
use App\Services\GalleryPeopleService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * Owner-facing People tab state: multi-select face filter, the conditional
 * scan trigger, the rename/merge modal and the analysis summary.
 */
trait ManagesGalleryPeople
{
    /** Selected people for the People tab filter (?people[]=1&people[]=2). */
    #[Url(as: 'people')]
    public array $personIds = [];

    public ?int $editingPersonId = null;

    public string $personName = '';

    public ?int $mergePersonInto = null;

    /** Search text for the owner's merge-target picker. */
    public string $mergeSearch = '';

    /**
     * Admin-only rollout gate for the Gallery People feature. When false no
     * People queries run and no scan/rename controls are exposed.
     */
    #[Computed]
    public function canUsePeopleFeature(): bool
    {
        return (bool) Auth::user()?->canSeePeopleFeature();
    }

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

    #[Computed]
    public function editingPerson(): ?GalleryPerson
    {
        if ($this->editingPersonId === null) {
            return null;
        }

        return $this->gallery->people()
            ->whereKey($this->editingPersonId)
            ->with(['faces' => fn ($query) => $query
                ->where('is_ignored', false)
                ->with('photo')
                ->orderByDesc('quality')
                ->orderBy('id')])
            ->first();
    }

    /**
     * @return Collection<int, GalleryPerson>
     */
    #[Computed]
    public function mergeTargets(): Collection
    {
        return $this->people
            ->reject(fn (GalleryPerson $person) => $person->id === $this->editingPersonId)
            ->values();
    }

    /**
     * @return Collection<int, GalleryPerson>
     */
    #[Computed]
    public function filteredMergeTargets(): Collection
    {
        $search = mb_strtolower(trim($this->mergeSearch));

        if ($search === '') {
            return $this->mergeTargets;
        }

        return $this->mergeTargets
            ->filter(function (GalleryPerson $person) use ($search): bool {
                $haystack = mb_strtolower(implode(' ', [
                    (string) ($person->name ?? ''),
                    $person->displayName(),
                    (string) $person->position,
                    (string) $person->id,
                ]));

                return str_contains($haystack, $search);
            })
            ->values();
    }

    #[Computed]
    public function selectedMergeTarget(): ?GalleryPerson
    {
        if ($this->mergePersonInto === null) {
            return null;
        }

        return $this->mergeTargets->firstWhere('id', (int) $this->mergePersonInto);
    }

    public function chooseMergeTarget(int $targetId): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        if (! $this->mergeTargets->contains('id', $targetId)) {
            return;
        }

        $this->mergePersonInto = $targetId;
        $this->resetValidation('mergePersonInto');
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

    public function openPersonEditor(int $personId): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $person = $this->gallery->people()
            ->whereKey($personId)
            ->whereHas('faces', fn ($query) => $query->where('is_ignored', false))
            ->first();

        if (! $person) {
            return;
        }

        $this->editingPersonId = $person->id;
        $this->personName = (string) ($person->name ?? '');
        $this->mergePersonInto = null;
        $this->mergeSearch = '';
        $this->resetValidation();
        $this->forgetPeopleComputed();
        $this->openModal('edit-person');
    }

    public function closePersonEditor(): void
    {
        $this->editingPersonId = null;
        $this->personName = '';
        $this->mergePersonInto = null;
        $this->mergeSearch = '';
        $this->closeModal('edit-person');
        $this->forgetPeopleComputed();
    }

    public function savePerson(): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $this->authorize('update', $this->gallery);

        if ($this->editingPersonId === null) {
            return;
        }

        $this->validate([
            'personName' => ['nullable', 'string', 'max:100'],
        ]);

        app(GalleryPeopleService::class)->renameFromInput(
            $this->gallery,
            $this->editingPersonId,
            $this->personName,
        );

        $this->toast()->success(__('Person renamed.'))->send();
        $this->closePersonEditor();
        $this->forgetPeopleComputed();
    }

    public function mergePerson(): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $this->authorize('update', $this->gallery);

        if ($this->editingPersonId === null) {
            return;
        }

        $this->validate([
            'mergePersonInto' => ['required', 'integer', 'min:1'],
        ], [
            'mergePersonInto.required' => __('Choose the person to merge into.'),
        ]);

        if ((int) $this->mergePersonInto === $this->editingPersonId) {
            return;
        }

        $sourceId = $this->editingPersonId;
        $target = app(GalleryPeopleService::class)->merge(
            $this->gallery,
            $sourceId,
            (int) $this->mergePersonInto,
        );

        if (! $target) {
            return;
        }

        $selected = array_values(array_unique(array_map(
            fn (int $id) => $id === $sourceId ? $target->id : $id,
            $this->personIds,
        )));
        sort($selected);
        $this->personIds = $selected;

        $this->toast()->success(__('People merged.'))->send();
        $this->editingPersonId = null;
        $this->personName = '';
        $this->mergePersonInto = null;
        $this->mergeSearch = '';
        $this->closeModal('edit-person');
        $this->forgetPeopleComputed();
        $this->forgetPhotoCollections();
    }

    public function removePersonFace(int $faceId): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $this->authorize('update', $this->gallery);

        if ($this->editingPersonId === null) {
            return;
        }

        $personId = $this->editingPersonId;

        app(GalleryPeopleService::class)->ignoreFace($this->gallery, $faceId);

        $stillExists = $this->gallery->people()
            ->whereKey($personId)
            ->whereHas('faces', fn ($query) => $query->where('is_ignored', false))
            ->exists();

        if (! $stillExists) {
            $this->personIds = array_values(array_diff($this->personIds, [$personId]));
            $this->closePersonEditor();
        }

        $this->toast()->success(__('Face removed from this person.'))->send();
        $this->forgetPeopleComputed();
        $this->forgetPhotoCollections();
    }

    protected function forgetPeopleComputed(): void
    {
        unset(
            $this->people,
            $this->totalPeople,
            $this->selectedPeople,
            $this->editingPerson,
            $this->mergeTargets,
            $this->filteredMergeTargets,
            $this->selectedMergeTarget,
            $this->faceScanState,
            $this->facesNeedWork,
            $this->canUsePeopleFeature,
        );
    }
}
