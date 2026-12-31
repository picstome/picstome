<?php

namespace App\Traits\Gallery;

use App\Models\Gallery;
use App\Models\GalleryPerson;
use App\Services\GalleryPeopleService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;

/**
 * Shared person editor used by the gallery People tab and the photo viewer
 * Closeup panel. Both components use the same Livewire properties, modal and
 * GalleryPeopleService mutations instead of maintaining two editing flows.
 */
trait ManagesPersonEditor
{
    public ?int $editingPersonId = null;

    public string $personName = '';

    public ?int $mergePersonInto = null;

    /** Search text for the owner's merge-target picker. */
    public string $mergeSearch = '';

    /**
     * Gallery whose people are being edited.
     */
    abstract protected function personGallery(): Gallery;

    /**
     * Invalidate component-specific caches after the person graph changed.
     *
     * @param  array<string, mixed>  $context
     */
    abstract protected function afterPersonEditorMutation(string $action, array $context = []): void;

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
     * @return Collection<int, GalleryPerson>
     */
    #[Computed]
    public function people(): Collection
    {
        if (! $this->canUsePeopleFeature) {
            return new Collection;
        }

        return app(GalleryPeopleService::class)->peopleForGallery($this->personGallery());
    }

    #[Computed]
    public function editingPerson(): ?GalleryPerson
    {
        if ($this->editingPersonId === null) {
            return null;
        }

        return $this->personGallery()->people()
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

    public function openPersonEditor(int $personId): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $person = $this->personGallery()->people()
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
        $this->forgetPersonEditorComputed();
        $this->openModal('edit-person');
    }

    public function closePersonEditor(): void
    {
        $this->editingPersonId = null;
        $this->personName = '';
        $this->mergePersonInto = null;
        $this->mergeSearch = '';
        $this->closeModal('edit-person');
        $this->forgetPersonEditorComputed();
    }

    public function savePerson(): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $this->authorize('update', $this->personGallery());

        if ($this->editingPersonId === null) {
            return;
        }

        $this->validate([
            'personName' => ['nullable', 'string', 'max:100'],
        ]);

        app(GalleryPeopleService::class)->renameFromInput(
            $this->personGallery(),
            $this->editingPersonId,
            $this->personName,
        );

        $this->toast()->success(__('Person renamed.'))->send();
        $this->closePersonEditor();
        $this->forgetPersonEditorComputed();
        $this->afterPersonEditorMutation('rename');
    }

    public function mergePerson(): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $this->authorize('update', $this->personGallery());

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
            $this->personGallery(),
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
        $this->forgetPersonEditorComputed();
        $this->afterPersonEditorMutation('merge', [
            'source_id' => $sourceId,
            'target_id' => $target->id,
        ]);
    }

    public function removePersonFace(int $faceId): void
    {
        abort_unless($this->canUsePeopleFeature, 403);

        $this->authorize('update', $this->personGallery());

        if ($this->editingPersonId === null) {
            return;
        }

        $personId = $this->editingPersonId;

        app(GalleryPeopleService::class)->ignoreFace($this->personGallery(), $faceId);

        $stillExists = $this->personGallery()->people()
            ->whereKey($personId)
            ->whereHas('faces', fn ($query) => $query->where('is_ignored', false))
            ->exists();

        if (! $stillExists) {
            $this->personIds = array_values(array_diff($this->personIds, [$personId]));
            $this->closePersonEditor();
        }

        $this->toast()->success(__('Face removed from this person.'))->send();
        $this->forgetPersonEditorComputed();
        $this->afterPersonEditorMutation('remove_face', [
            'person_id' => $personId,
            'face_id' => $faceId,
        ]);
    }

    protected function forgetPersonEditorComputed(): void
    {
        unset(
            $this->people,
            $this->editingPerson,
            $this->mergeTargets,
            $this->filteredMergeTargets,
            $this->selectedMergeTarget,
        );
    }
}
