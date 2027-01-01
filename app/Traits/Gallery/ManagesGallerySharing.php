<?php

namespace App\Traits\Gallery;

use App\Models\FtpAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;

/**
 * Gallery sharing, public visibility, management sections and camera (FTP)
 * upload settings.
 */
trait ManagesGallerySharing
{
    /**
     * Active section inside the Manage view: share, gallery or camera.
     */
    public string $manageSection = 'share';

    /**
     * Open the Manage view directly on one of its sections. The header
     * "Manage" button lands on the gallery details while "Share" jumps to
     * the share settings so both entry points are one click away.
     */
    public function openManage(string $section = 'share'): void
    {
        $this->authorize('update', $this->gallery);

        $this->activeTab = 'manage';
        $this->manageSection = in_array($section, ['share', 'gallery', 'camera'], true)
            ? $section
            : 'share';
    }

    public function setManageSection(string $section): void
    {
        $this->authorize('update', $this->gallery);

        if (! in_array($section, ['share', 'gallery', 'camera'], true)) {
            return;
        }

        $this->activeTab = 'manage';
        $this->manageSection = $section;
    }

    public function share(): void
    {
        $this->authorize('update', $this->gallery);

        $this->shareForm->gallery = $this->gallery;
        $this->shareForm->gallery->is_shared = true;

        $this->shareForm->update();

        $this->gallery = $this->gallery->fresh();
        $this->shareForm->gallery = $this->gallery;

        $this->dispatch('gallery-sharing-changed');
        $this->dispatch('gallery-settings-saved');
    }

    public function toggleShareWatermark(): void
    {
        $this->authorize('update', $this->gallery);

        $this->shareForm->toggleWatermarked();

        $this->autosaveShareOptions();
    }

    public function toggleShareDownloads(): void
    {
        $this->authorize('update', $this->gallery);

        $this->shareForm->toggleDownloadable();

        $this->autosaveShareOptions();
    }

    /**
     * Persist a shared gallery option immediately after a switch or field
     * change. Before the gallery is shared the form waits for "Share gallery"
     * so configuring options never creates a public link by accident.
     */
    public function autosaveShareOptions(): void
    {
        if (! $this->gallery->is_shared) {
            return;
        }

        $this->authorize('update', $this->gallery);

        $this->resetValidation();
        $this->shareForm->gallery = $this->gallery;

        try {
            $this->shareForm->autosave();
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                foreach ($messages as $message) {
                    $this->addError($key, $message);
                }
            }

            return;
        }

        $this->gallery = $this->gallery->fresh();
        $this->shareForm->gallery = $this->gallery;

        $this->validateShareDependentFields();
        $this->dispatch('gallery-sharing-changed');

        if ($this->getErrorBag()->isEmpty()) {
            $this->dispatch('gallery-settings-saved');
        }
    }

    /**
     * Persist the gallery details form after a field change (name, photoshoot
     * or expiration date) and show the subtle saved confirmation.
     */
    public function autosaveGalleryDetails(): void
    {
        $this->resetValidation();

        try {
            $this->saveGalleryDetails();
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $key => $messages) {
                foreach ($messages as $message) {
                    $this->addError($key, $message);
                }
            }

            return;
        }

        $this->dispatch('gallery-settings-saved');
    }

    protected function saveGalleryDetails(): void
    {
        $this->authorize('update', $this->gallery);

        $this->form->update();

        $this->gallery = $this->gallery->fresh();
        $this->form->gallery = $this->gallery;
        $this->keepOriginalSize = (bool) $this->gallery->keep_original_size;
    }

    /**
     * Dependent fields cannot be enabled without a value. The form keeps the
     * switch on and shows an error under the field until it is completed; the
     * option itself is simply stored as off until then.
     */
    protected function validateShareDependentFields(): void
    {
        if ($this->shareForm->limitedSelection && blank($this->shareForm->selectionLimit)) {
            $this->addError('shareForm.selectionLimit', __('Enter a selection limit.'));
        }

        if ($this->shareForm->passwordProtected
            && blank($this->shareForm->password)
            && ! $this->shareForm->hasLegacyHashedPassword()) {
            $this->addError('shareForm.password', __('Enter a password.'));
        }

        if ($this->shareForm->descriptionEnabled && blank($this->shareForm->description)) {
            $this->addError('shareForm.description', __('Write a description.'));
        }
    }

    public function disableSharing(): void
    {
        $this->authorize('update', $this->gallery);

        $this->gallery->update(['is_shared' => false]);
        $this->gallery = $this->gallery->fresh();
        $this->shareForm->gallery = $this->gallery;

        $this->dispatch('gallery-sharing-changed');
        $this->dispatch('gallery-settings-saved');
    }

    public function togglePublic(): void
    {
        $this->authorize('update', $this->gallery);

        $this->gallery->togglePublic();
        $this->gallery = $this->gallery->fresh();

        // The public toggle may clear or restore the expiration date and
        // original-size preference; keep the inline gallery form in sync
        // without discarding unsaved name or photoshoot edits.
        $this->form->expirationDate = $this->gallery->expiration_date
            ? Carbon::parse($this->gallery->expiration_date)->format('Y-m-d')
            : null;
        $this->form->keepOriginalSize = (bool) $this->gallery->keep_original_size;
        $this->keepOriginalSize = (bool) $this->gallery->keep_original_size;

        $this->dispatch('gallery-public-changed');
        $this->dispatch('gallery-settings-saved');
    }

    /**
     * The live watcher detected that camera uploads were paused because the
     * team ran out of storage. Refresh the storage figures and surface the
     * banner so the photographer knows before the next shot.
     */
    #[On('ftp-quota-paused')]
    public function handleQuotaPaused(): void
    {
        $team = $this->gallery->team;

        $this->remainingStorageBytes = $team->remainingStorageBytes(fresh: true);

        unset($this->ftpAccount);
    }

    #[Computed]
    public function team()
    {
        return Auth::user()?->currentTeam;
    }

    #[Computed]
    public function ftpAccount(): ?FtpAccount
    {
        return FtpAccount::where('team_id', $this->gallery->team_id)->first();
    }

    public function toggleFtpPassword(): void
    {
        $this->showFtpPassword = ! $this->showFtpPassword;
    }

    /**
     * Start or stop routing camera uploads into this gallery. The team's
     * credentials never change, so cameras stay configured.
     */
    public function toggleFtpUploads(): void
    {
        $this->authorize('update', $this->gallery);

        // Camera upload is available on every plan, but a team with no space
        // left has nothing to route to: the ingestor would discard the shots.
        if (! $this->gallery->team->hasStorageLeft()) {
            $this->toast()
                ->error(__('Camera uploads are paused: no storage left.'))
                ->send();

            return;
        }

        if (! $account = $this->ftpAccount) {
            $account = FtpAccount::provisionForTeam($this->gallery->team);

            if (! $account) {
                $this->toast()->error(__('Could not reach the upload server. Please try again.'))->send();

                return;
            }
        }

        $routed = $account->routesTo($this->gallery);

        $account->routeTo($routed ? null : $this->gallery);

        if (! $routed) {
            // Live sessions deliver camera originals, so they follow the same
            // preference used when creating a gallery.
            $this->gallery->update(['keep_original_size' => $this->keepOriginalSize]);
        }

        unset($this->ftpAccount);
        $this->dispatch('gallery-settings-saved');
    }

    /**
     * Live sessions upload camera originals, so the gallery stores them at
     * their original size unless the photographer turns it off. The choice is
     * remembered as the default for the next gallery as well, so the create
     * gallery modal keeps showing the same preference.
     */
    public function updatedKeepOriginalSize(bool $value): void
    {
        $this->authorize('update', $this->gallery);

        $this->gallery->update(['keep_original_size' => $value]);

        // Keep the gallery form in sync so it never shows a stale value.
        $this->keepOriginalSize = $value;
        $this->form->keepOriginalSize = $value;

        Auth::user()?->rememberGalleryDefaults(['keep_original_size' => $value]);
        $this->dispatch('gallery-settings-saved');
    }

    /**
     * Save the original-size switch immediately from the Gallery section; it
     * is a selector, so it does not need the details form's Save button.
     */
    public function toggleKeepOriginalSize(): void
    {
        $this->authorize('update', $this->gallery);

        $this->updatedKeepOriginalSize(! (bool) $this->gallery->keep_original_size);
    }
}
