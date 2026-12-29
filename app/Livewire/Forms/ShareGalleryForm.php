<?php

namespace App\Livewire\Forms;

use App\Models\Gallery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Attributes\Validate;
use Livewire\Form;

/**
 * Stores the share modal state and writes the chosen options back as the
 * user's default for future galleries. Passwords and descriptions are never
 * persisted as defaults.
 */
class ShareGalleryForm extends Form
{
    public Gallery $gallery;

    #[Validate('required|boolean')]
    public $selectable = false;

    #[Validate('required|boolean')]
    public $downloadable = false;

    #[Validate('nullable|required_if:limitedSelection,true|integer')]
    public $selectionLimit = null;

    #[Validate('required|boolean')]
    public $limitedSelection = false;

    #[Validate('required|boolean')]
    public $passwordProtected = false;

    #[Validate('nullable|required_if:passwordProtected,true')]
    public $password = null;

    #[Validate('required|boolean')]
    public $watermarked = false;

    #[Validate('required|boolean')]
    public $versionsVisible = false;

    #[Validate('required|boolean')]
    public $descriptionEnabled = false;

    #[Validate('nullable|required_if:descriptionEnabled,true|string|max:1000')]
    public $description = null;

    #[Validate('required|boolean')]
    public $commentsEnabled = true;

    #[Validate('required|boolean')]
    public $annotationsEnabled = false;

    #[Validate('required|boolean')]
    public $peopleNamingEnabled = false;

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
            $this->passwordProtected = (bool) $gallery->share_password;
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
        $this->validate();

        if ($this->annotationsEnabled) {
            $this->commentsEnabled = true;
        }

        $annotationsEnabled = $this->annotationsEnabled && $this->commentsEnabled;

        // Keep the form in sync with the persisted invariant so the switch
        // reflects the saved state after sharing.
        $this->annotationsEnabled = $annotationsEnabled;

        $canNamePeople = (bool) Auth::user()?->canSeePeopleFeature();

        $attributes = [
            'is_share_selectable' => $this->selectable,
            'is_share_downloadable' => $this->downloadable,
            'is_share_watermarked' => $this->watermarked,
            'is_share_versions_visible' => $this->versionsVisible,
            'share_selection_limit' => $this->limitedSelection
                ? $this->selectionLimit
                : null,
            'share_password' => $this->passwordProtected && $this->password
                ? Hash::make($this->password)
                : null,
            'share_description' => $this->descriptionEnabled && $this->description
                ? $this->description
                : null,
            'are_comments_enabled' => $this->commentsEnabled,
            'are_annotations_enabled' => $annotationsEnabled,
        ];

        if ($canNamePeople) {
            $attributes['share_clients_can_rename_people'] = (bool) $this->peopleNamingEnabled;
        }

        $this->gallery->update($attributes);

        $defaults = [
            'selectable' => (bool) $this->selectable,
            'downloadable' => (bool) $this->downloadable,
            'limited_selection' => (bool) $this->limitedSelection,
            'selection_limit' => $this->limitedSelection ? $this->selectionLimit : null,
            'password_protected' => (bool) $this->passwordProtected,
            'watermarked' => (bool) $this->watermarked,
            'description_enabled' => (bool) $this->descriptionEnabled,
            'comments_enabled' => (bool) $this->commentsEnabled,
            'annotations_enabled' => $annotationsEnabled,
            'versions_visible' => (bool) $this->versionsVisible,
        ];

        if ($canNamePeople) {
            $defaults['people_naming_enabled'] = (bool) $this->peopleNamingEnabled;
        }

        Auth::user()?->rememberShareGalleryDefaults($defaults);
    }
}
