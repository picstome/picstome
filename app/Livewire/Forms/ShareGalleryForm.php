<?php

namespace App\Livewire\Forms;

use App\Models\Gallery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Livewire\Form;

/**
 * Stores the share panel state and writes the chosen options back as the
 * user's default for future galleries. Passwords and descriptions are never
 * persisted as defaults.
 */
class ShareGalleryForm extends Form
{
    public Gallery $gallery;

    public $selectable = false;

    public $downloadable = false;

    public $selectionLimit = null;

    public $limitedSelection = false;

    public $passwordProtected = false;

    public $password = null;

    public $watermarked = false;

    public $versionsVisible = false;

    public $descriptionEnabled = false;

    public $description = null;

    public $commentsEnabled = true;

    public $annotationsEnabled = false;

    public $peopleNamingEnabled = false;

    /**
     * Strict rules used when the photographer presses "Share gallery" or when
     * the existing explicit save action is called.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'selectable' => ['required', 'boolean'],
            'downloadable' => ['required', 'boolean'],
            'limitedSelection' => ['required', 'boolean'],
            'selectionLimit' => ['nullable', Rule::requiredIf(fn () => (bool) $this->limitedSelection), 'integer'],
            'passwordProtected' => ['required', 'boolean'],
            'password' => [
                'nullable',
                'string',
                'max:255',
                Rule::requiredIf(fn () => (bool) $this->passwordProtected
                    && blank($this->password)
                    && ! $this->hasLegacyHashedPassword()),
            ],
            'watermarked' => ['required', 'boolean'],
            'versionsVisible' => ['required', 'boolean'],
            'descriptionEnabled' => ['required', 'boolean'],
            'description' => ['nullable', Rule::requiredIf(fn () => (bool) $this->descriptionEnabled), 'string', 'max:1000'],
            'commentsEnabled' => ['required', 'boolean'],
            'annotationsEnabled' => ['required', 'boolean'],
            'peopleNamingEnabled' => ['required', 'boolean'],
        ];
    }

    /**
     * Switch changes save immediately while the gallery is already shared.
     * Dependent fields that are still empty (password, selection limit or
     * description) are persisted as not set until the user completes them,
     * so one half-filled field never blocks an unrelated switch.
     *
     * @return array<string, mixed>
     */
    public function autosaveRules(): array
    {
        return [
            'selectable' => ['required', 'boolean'],
            'downloadable' => ['required', 'boolean'],
            'limitedSelection' => ['required', 'boolean'],
            'selectionLimit' => ['nullable', 'integer'],
            'passwordProtected' => ['required', 'boolean'],
            'password' => ['nullable', 'string', 'max:255'],
            'watermarked' => ['required', 'boolean'],
            'versionsVisible' => ['required', 'boolean'],
            'descriptionEnabled' => ['required', 'boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
            'commentsEnabled' => ['required', 'boolean'],
            'annotationsEnabled' => ['required', 'boolean'],
            'peopleNamingEnabled' => ['required', 'boolean'],
        ];
    }

    public function hasStoredPassword(): bool
    {
        return (bool) ($this->gallery->is_shared && $this->gallery->getAttribute('share_password'));
    }

    /**
     * Existing galleries may still have a one-way bcrypt hash from before the
     * password became visible in the share panel. Those values cannot be shown
     * again; entering a new password replaces the hash with the visible value.
     */
    public function hasLegacyHashedPassword(): bool
    {
        if (! $this->hasStoredPassword()) {
            return false;
        }

        return Hash::isHashed($this->gallery->getAttribute('share_password'));
    }

    /**
     * Watermark and downloads are mutually exclusive. The last switch the
     * photographer presses wins, in either direction.
     */
    public function updatedWatermarked($value): void
    {
        if ((bool) $value) {
            $this->downloadable = false;
        }
    }

    public function updatedDownloadable($value): void
    {
        if ((bool) $value) {
            $this->watermarked = false;
        }
    }

    public function toggleWatermarked(): void
    {
        $this->watermarked = ! (bool) $this->watermarked;
        $this->updatedWatermarked($this->watermarked);
    }

    public function toggleDownloadable(): void
    {
        $this->downloadable = ! (bool) $this->downloadable;
        $this->updatedDownloadable($this->downloadable);
    }

    /**
     * Annotations are pinned comments: enabling them also enables comments.
     */
    public function updatedAnnotationsEnabled($value): void
    {
        if ((bool) $value) {
            $this->commentsEnabled = true;
        }
    }

    /**
     * Comments are required for annotations, so disabling comments disables
     * annotations as well.
     */
    public function updatedCommentsEnabled($value): void
    {
        if (! (bool) $value) {
            $this->annotationsEnabled = false;
        }
    }

    /**
     * Seed the form from the gallery when it is already shared, otherwise from
     * the authenticated user's remembered defaults.
     */
    public function setGallery(Gallery $gallery): void
    {
        $this->gallery = $gallery;
        $this->password = null;

        if ($gallery->is_shared) {
            $this->selectable = (bool) $gallery->is_share_selectable;
            $this->downloadable = (bool) $gallery->is_share_downloadable;
            $this->selectionLimit = $gallery->share_selection_limit;
            $this->limitedSelection = $gallery->is_share_selectable && $gallery->share_selection_limit;
            $storedPassword = $gallery->share_password;
            $this->passwordProtected = (bool) $storedPassword;
            $this->password = $storedPassword && ! Hash::isHashed($storedPassword)
                ? $storedPassword
                : null;
            $this->watermarked = (bool) $gallery->is_share_watermarked;
            $this->versionsVisible = (bool) $gallery->is_share_versions_visible;
            $this->descriptionEnabled = ! empty($gallery->share_description);
            $this->description = $gallery->share_description;
            $this->commentsEnabled = (bool) $gallery->are_comments_enabled;
            $this->annotationsEnabled = (bool) $gallery->are_annotations_enabled && $this->commentsEnabled;
            $this->peopleNamingEnabled = (bool) (
                Auth::user()?->canSeePeopleFeature()
                && $gallery->share_clients_can_rename_people
            );

            return;
        }

        $defaults = Auth::user()?->shareGalleryDefaults() ?? [];

        $this->selectable = (bool) ($defaults['selectable'] ?? false);
        $this->downloadable = (bool) ($defaults['downloadable'] ?? false);
        $this->selectionLimit = $defaults['selection_limit'] ?? null;
        $this->limitedSelection = (bool) ($defaults['limited_selection'] ?? false);
        $this->passwordProtected = (bool) ($defaults['password_protected'] ?? false);
        $this->watermarked = (bool) ($defaults['watermarked'] ?? false);
        $this->versionsVisible = (bool) ($defaults['versions_visible'] ?? false);
        $this->descriptionEnabled = (bool) ($defaults['description_enabled'] ?? false);
        $this->description = null;
        $this->commentsEnabled = (bool) ($defaults['comments_enabled'] ?? true);
        $this->annotationsEnabled = (bool) ($defaults['annotations_enabled'] ?? false) && $this->commentsEnabled;
        $this->peopleNamingEnabled = (bool) (
            Auth::user()?->canSeePeopleFeature()
            && ($defaults['people_naming_enabled'] ?? false)
        );
    }

    /**
     * Update the gallery and remember the selected booleans as defaults.
     */
    public function update(): void
    {
        $this->persist($this->rules());
    }

    /**
     * Save an individual change from the shared gallery panel without forcing
     * unfinished dependent fields to block the whole request.
     */
    public function autosave(): void
    {
        $this->persist($this->autosaveRules());
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    protected function persist(array $rules): void
    {
        $this->normalizeDependencies();

        $this->validate($rules);

        $canNamePeople = (bool) Auth::user()?->canSeePeopleFeature();

        $attributes = [
            'is_share_selectable' => (bool) $this->selectable,
            'is_share_downloadable' => (bool) $this->downloadable,
            'is_share_watermarked' => (bool) $this->watermarked,
            'is_share_versions_visible' => (bool) $this->versionsVisible,
            'share_selection_limit' => $this->normalizedSelectionLimit(),
            'share_description' => $this->normalizedDescription(),
            'are_comments_enabled' => (bool) $this->commentsEnabled,
            'are_annotations_enabled' => (bool) ($this->annotationsEnabled && $this->commentsEnabled),
        ];

        if (! $this->passwordProtected) {
            $attributes['share_password'] = null;
        } elseif (filled($this->password)) {
            $attributes['share_password'] = (string) $this->password;
        } elseif (! $this->hasStoredPassword()) {
            $attributes['share_password'] = null;
        }

        if ($canNamePeople) {
            $attributes['share_clients_can_rename_people'] = (bool) $this->peopleNamingEnabled;
        }

        $this->gallery->update($attributes);

        if (! $this->passwordProtected) {
            $this->password = null;
        }

        $defaults = [
            'selectable' => (bool) $this->selectable,
            'downloadable' => (bool) $this->downloadable,
            'limited_selection' => (bool) $this->limitedSelection,
            'selection_limit' => $this->normalizedSelectionLimit(),
            'password_protected' => (bool) $this->passwordProtected,
            'watermarked' => (bool) $this->watermarked,
            'description_enabled' => (bool) $this->descriptionEnabled,
            'comments_enabled' => (bool) $this->commentsEnabled,
            'annotations_enabled' => (bool) ($this->annotationsEnabled && $this->commentsEnabled),
            'versions_visible' => (bool) $this->versionsVisible,
        ];

        if ($canNamePeople) {
            $defaults['people_naming_enabled'] = (bool) $this->peopleNamingEnabled;
        }

        Auth::user()?->rememberShareGalleryDefaults($defaults);
    }

    /**
     * Enforce the UI invariants on the server too, so autosave cannot persist
     * an impossible combination (watermark + downloads, comments off with
     * annotations on).
     */
    protected function normalizeDependencies(): void
    {
        if ($this->watermarked) {
            $this->downloadable = false;
        }

        if ($this->annotationsEnabled) {
            $this->commentsEnabled = true;
        }

        if (! $this->commentsEnabled) {
            $this->annotationsEnabled = false;
        }
    }

    protected function normalizedSelectionLimit(): ?int
    {
        if (! $this->limitedSelection || ! filled($this->selectionLimit) || ! is_numeric($this->selectionLimit)) {
            return null;
        }

        return (int) $this->selectionLimit;
    }

    protected function normalizedDescription(): ?string
    {
        if (! $this->descriptionEnabled || ! filled($this->description)) {
            return null;
        }

        return (string) $this->description;
    }
}
