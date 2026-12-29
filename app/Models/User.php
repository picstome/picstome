<?php

namespace App\Models;

use App\HasAvatar;
use App\Notifications\VerifyEmail;
use App\Services\AccountDeletionService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property-read string $avatar_url Uploaded profile photo, or the generated initials avatar ({@see HasAvatar}).
 */
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasAvatar, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'language',
        'referral_code',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'meta_registration_pending_at' => 'datetime',
            'meta_registration_completed_at' => 'datetime',
            'password' => 'hashed',
            'gallery_preferences' => 'array',
            'attr_at' => 'datetime',
            'attr_json' => 'array',
        ];
    }

    public function galleryDefaults(): array
    {
        return array_merge([
            'keep_original_size' => true,
        ], $this->gallery_preferences['gallery_defaults'] ?? []);
    }

    public function shareGalleryDefaults(): array
    {
        return array_merge([
            'selectable' => false,
            'downloadable' => false,
            'limited_selection' => false,
            'selection_limit' => null,
            'password_protected' => false,
            'watermarked' => false,
            'description_enabled' => false,
            'comments_enabled' => true,
            'annotations_enabled' => false,
            'people_naming_enabled' => false,
            'versions_visible' => false,
        ], $this->gallery_preferences['share_gallery_defaults'] ?? []);
    }

    public function rememberGalleryDefaults(array $defaults): void
    {
        $preferences = $this->gallery_preferences ?? [];
        $preferences['gallery_defaults'] = array_merge($this->galleryDefaults(), $defaults);

        $this->forceFill(['gallery_preferences' => $preferences])->save();
    }

    public function rememberShareGalleryDefaults(array $defaults): void
    {
        $preferences = $this->gallery_preferences ?? [];
        $preferences['share_gallery_defaults'] = array_merge($this->shareGalleryDefaults(), $defaults);

        $this->forceFill(['gallery_preferences' => $preferences])->save();
    }

    public function ownedTeams()
    {
        return $this->hasMany(Team::class);
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function currentTeam(): BelongsTo
    {
        if (is_null($this->current_team_id)) {
            $this->switchTeam($this->personalTeam());
        }

        return $this->belongsTo(Team::class, 'current_team_id');
    }

    public function switchTeam(Team $team)
    {
        abort_unless($this->ownedTeams()->whereKey($team->getKey())->exists(), 403);

        $this->forceFill([
            'current_team_id' => $team->id,
        ])->save();

        $this->setRelation('currentTeam', $team);

        return true;
    }

    public function personalTeam()
    {
        return $this->ownedTeams->where('personal_team', true)->first();
    }

    public function sendEmailVerificationNotification()
    {
        $this->notify(
            (new VerifyEmail(session('verification.redirect')))
                ->locale($this->language ?? app()->getLocale())
        );
    }

    /**
     * Locale used by queued notifications, which run outside the SetLocale
     * middleware and would otherwise fall back to the application default.
     */
    public function preferredLocale(): ?string
    {
        return $this->language;
    }

    /**
     * Passwordless accounts have no password until the user sets one.
     */
    public function hasPassword(): bool
    {
        return filled($this->password);
    }

    /**
     * Keep the guard's remember-me hash working when the password is null.
     */
    public function getAuthPassword()
    {
        return (string) $this->password;
    }

    protected function isAdmin(): Attribute
    {
        return Attribute::get(function () {
            $adminEmails = config('picstome.admin_emails', []);

            return in_array($this->email, $adminEmails, true);
        });
    }

    /**
     * Whether the account belongs to a platform administrator.
     *
     * `is_admin` is an accessor, not a column, so the raw property access is
     * kept in one place.
     */
    public function isAdministrator(): bool
    {
        return (bool) $this->is_admin;
    }

    /**
     * Whether the user can see the Picstome Sync integration while it is in
     * testing. The feature flag lets us hide it everywhere later.
     */
    public function canSeeSyncFeature(): bool
    {
        if (! config('picstome.sync_feature_enabled', true)) {
            return false;
        }

        return ! config('picstome.sync_feature_admin_only', true)
            || $this->isAdministrator();
    }

    /**
     * Whether this user can use the Gallery People / face grouping feature.
     * The rollout switch lets it be tested by admins before opening it up.
     */
    public function canSeePeopleFeature(): bool
    {
        if (! config('picstome.faces_feature_enabled', true)) {
            return false;
        }

        return ! config('picstome.faces_feature_admin_only', true)
            || $this->isAdministrator();
    }

    /**
     * Delete the user account and all associated data.
     *
     * Delegates to `AccountDeletionService`, which also revokes Stripe
     * subscriptions, the SFTPGo user and the Acumbamail subscriptions. The
     * account removal is irreversible.
     */
    public function deleteAccount(): void
    {
        app(AccountDeletionService::class)->purge($this);
    }
}
