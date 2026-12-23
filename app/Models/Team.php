<?php

namespace App\Models;

use App\Notifications\StorageAlmostFull;
use App\Services\FakePaymentService;
use App\Services\StorageUsageService;
use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Stringable;
use Laravel\Cashier\Billable;
use Stevebauman\Purify\Casts\PurifyHtmlOnGet;

class Team extends Model
{
    use Billable;

    /** @use HasFactory<TeamFactory> */
    use HasFactory;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updated(function (Team $team): void {
            if (! $team->wasChanged(['custom_storage_limit', 'lifetime_at'])) {
                return;
            }

            // Reload first so the flags are dirty even when the in-memory
            // model did not have the previously stored values loaded.
            $team->refresh();

            $team->forceFill([
                'storage_limit_notification_sent_at' => null,
                'storage_alert_dismissed_at' => null,
            ])->saveQuietly();
        });
    }

    public function canStoreFile(int $size): bool
    {
        if ($this->storage_limit === null) {
            return true;
        }

        // Quota decisions must see the current bytes, not the cached display
        // value: an upload accepted on a ten-minute-old total can overflow
        // the plan.
        return (StorageUsageService::forTeamFresh($this) + $size) <= $this->storage_limit;
    }

    /**
     * Remaining storage in bytes, or null when the plan is unlimited.
     */
    public function remainingStorageBytes(bool $fresh = false): ?int
    {
        if ($this->storage_limit === null) {
            return null;
        }

        $used = $fresh
            ? StorageUsageService::forTeamFresh($this)
            : StorageUsageService::forTeam($this);

        return max(0, $this->storage_limit - $used);
    }

    protected function casts()
    {
        return [
            'personal_team' => 'boolean',
            'lifetime_at' => 'datetime',
            'meta_purchase_tracked_at' => 'datetime',
            'bio' => PurifyHtmlOnGet::class,
            'other_social_links' => 'array',
            'portfolio_public_disabled' => 'boolean',
            'stripe_onboarded' => 'boolean',
            'show_pay_button' => 'boolean',
            'bizum_enabled' => 'boolean',
            'bank_transfer_enabled' => 'boolean',
            'phone_required' => 'boolean',
            'stripe_test_mode' => 'boolean',
            'stripe_test_onboarded' => 'boolean',
            'dismissed_setup_steps' => 'array',
            'storage_limit_notification_sent_at' => 'datetime',
            'storage_alert_dismissed_at' => 'datetime',
            'payment_failed_at' => 'datetime',
            'payment_failed_notified_at' => 'datetime',
            'plan_downgraded_at' => 'datetime',
            'subscription_expiring_notified_on' => 'date',
            'deletion_warning_sent_at' => 'datetime',
            'deletion_due_at' => 'datetime',
        ];
    }

    public function getInstagramUrlAttribute()
    {
        return $this->instagram_handle ? "https://instagram.com/{$this->instagram_handle}" : null;
    }

    public function getYoutubeUrlAttribute()
    {
        return $this->youtube_handle ? "https://youtube.com/{$this->youtube_handle}" : null;
    }

    public function getFacebookUrlAttribute()
    {
        return $this->facebook_handle ? "https://facebook.com/{$this->facebook_handle}" : null;
    }

    public function getXUrlAttribute()
    {
        return $this->x_handle ? "https://x.com/{$this->x_handle}" : null;
    }

    public function getTiktokUrlAttribute()
    {
        return $this->tiktok_handle ? "https://tiktok.com/@{$this->tiktok_handle}" : null;
    }

    public function getTwitchUrlAttribute()
    {
        return $this->twitch_handle ? "https://twitch.tv/{$this->twitch_handle}" : null;
    }

    public function hasSocialLinks(): bool
    {
        return $this->instagram_url || $this->youtube_url || $this->facebook_url || $this->x_url || $this->tiktok_url || $this->twitch_url || $this->website_url || $this->other_social_links;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function photoshoots()
    {
        return $this->hasMany(Photoshoot::class);
    }

    public function customers()
    {
        return $this->hasMany(Customer::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function galleries()
    {
        return $this->hasMany(Gallery::class);
    }

    public function galleryArchives()
    {
        return $this->hasMany(GalleryArchive::class);
    }

    public function ftpAccount()
    {
        return $this->hasOne(FtpAccount::class);
    }

    public function contracts()
    {
        return $this->hasMany(Contract::class);
    }

    public function contractTemplates()
    {
        return $this->hasMany(ContractTemplate::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function invoiceSetting()
    {
        return $this->hasOne(InvoiceSetting::class);
    }

    /**
     * @return HasOne<BookingSetting, $this>
     */
    public function bookingSetting(): HasOne
    {
        return $this->hasOne(BookingSetting::class);
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * @return HasMany<AvailabilityWindow, $this>
     */
    public function availabilityWindows(): HasMany
    {
        return $this->hasMany(AvailabilityWindow::class);
    }

    /**
     * @return HasMany<CalendarBlock, $this>
     */
    public function calendarBlocks(): HasMany
    {
        return $this->hasMany(CalendarBlock::class);
    }

    public function bioLinks()
    {
        return $this->hasMany(BioLink::class)->orderBy('order');
    }

    public function calculatorState(): HasOne
    {
        return $this->hasOne(CalculatorState::class);
    }

    public function updateBrandLogo(UploadedFile $image)
    {
        tap($this->brand_logo_path, function ($previous) use ($image) {
            $this->update([
                'brand_logo_path' => $image->store(
                    $this->storage_path, ['disk' => config('picstome.disk')]
                ),
            ]);

            if ($previous) {
                Storage::disk(config('picstome.disk'))->delete($previous);
            }
        });
    }

    protected function brandLogoUrl(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->brand_logo_path) {
                return null;
            }

            $originalUrl = Storage::disk(config('picstome.disk'))->url($this->brand_logo_path);

            return Str::of($originalUrl)
                ->when(config('picstome.photo_cdn_domain') === 'wsrv.nl', function (Stringable $string) {
                    return Str::of('https://wsrv.nl/')
                        ->append('?url=', urlencode($string->toString()))
                        ->append('&q=90&output=webp');
                })
                ->when(config('picstome.photo_cdn_domain') === 'bunny', function (Stringable $string) {
                    return $string->append('?quality=90&format=webp');
                });
        });
    }

    /**
     * Store a new watermark image and keep the team on the image type.
     */
    public function updateBrandWatermark(UploadedFile $image): void
    {
        tap($this->brand_watermark_path, function ($previous) use ($image) {
            $this->update([
                'brand_watermark_path' => $image->store(
                    $this->storage_path, ['disk' => config('picstome.disk')]
                ),
                'brand_watermark_type' => 'image',
            ]);

            if ($previous) {
                Storage::disk(config('picstome.disk'))->delete($previous);
            }
        });
    }

    /**
     * Determine whether the team has an active watermark.
     *
     * The explicit type decides which asset is active, so switching between
     * image and text never falls back to the other asset by accident.
     */
    public function hasBrandWatermark(): bool
    {
        return $this->isTextWatermark()
            ? filled($this->brand_watermark_text)
            : filled($this->brand_watermark_path);
    }

    /**
     * Determine whether the active watermark is text.
     */
    public function isTextWatermark(): bool
    {
        return $this->brand_watermark_type === 'text';
    }

    protected function brandWatermarkType(): Attribute
    {
        return Attribute::get(fn (?string $value): string => $value ?: 'image');
    }

    protected function brandWatermarkSize(): Attribute
    {
        return Attribute::get(fn (?string $value): string => $value ?: 'md');
    }

    /**
     * Opacity used by the shared gallery overlays.
     *
     * The column stores transparency, where 0 is fully opaque and 100 is
     * invisible, so it is inverted for CSS.
     */
    protected function brandWatermarkOpacity(): Attribute
    {
        return Attribute::get(function (): float {
            $transparency = $this->brand_watermark_transparency;

            if ($transparency === null) {
                return 1.0;
            }

            return max(0.0, min(1.0, (100 - (int) $transparency) / 100));
        });
    }

    protected function brandWatermarkUrl(): Attribute
    {
        return Attribute::get(
            fn () => $this->isTextWatermark() ? null : $this->brand_watermark_image_url
        );
    }

    /**
     * Image URL independent of the active watermark type, used by the settings
     * preview when a team switches from text back to an existing image.
     */
    protected function brandWatermarkImageUrl(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->brand_watermark_path) {
                return null;
            }

            $originalUrl = Storage::disk(config('picstome.disk'))->url($this->brand_watermark_path);

            return Str::of($originalUrl)
                ->when(config('picstome.photo_cdn_domain') === 'wsrv.nl', function (Stringable $string) {
                    return Str::of('https://wsrv.nl/')
                        ->append('?url=', urlencode($string->toString()))
                        ->append('&q=90&output=webp');
                })
                ->when(config('picstome.photo_cdn_domain') === 'bunny', function (Stringable $string) {
                    return $string->append('?quality=90&format=webp');
                });
        });
    }

    public function updateBrandLogoIcon(UploadedFile $image)
    {
        tap($this->brand_logo_icon_path, function ($previous) use ($image) {
            $this->update([
                'brand_logo_icon_path' => $image->store(
                    $this->storage_path, ['disk' => config('picstome.disk')]
                ),
            ]);

            if ($previous) {
                Storage::disk(config('picstome.disk'))->delete($previous);
            }
        });
    }

    protected function brandLogoIconUrl(): Attribute
    {
        return Attribute::get(function () {
            if (! $this->brand_logo_icon_path) {
                return null;
            }

            $originalUrl = Storage::disk(config('picstome.disk'))->url($this->brand_logo_icon_path);

            return Str::of($originalUrl)
                ->when(config('picstome.photo_cdn_domain') === 'wsrv.nl', function (Stringable $string) {
                    return Str::of('https://wsrv.nl/')
                        ->append('?url=', urlencode($string->toString()))
                        ->append('&q=90&output=webp');
                })
                ->when(config('picstome.photo_cdn_domain') === 'bunny', function (Stringable $string) {
                    return $string->append('?quality=90&format=webp');
                });
        });
    }

    protected function storagePath(): Attribute
    {
        return Attribute::get(function () {
            return "teams/{$this->id}";
        });
    }

    protected function storageUsedGb(): Attribute
    {
        return Attribute::get(function () {
            $bytes = $this->calculateStorageUsed();
            $limit = $this->storage_limit;

            // Below 1 GB the MB figure is much easier to read (and the free
            // plan is exactly 1 GB). Keep MB for a 1 GB plan even when a
            // lowered limit leaves the team slightly over quota.
            if ($bytes < 1073741824 || ($limit !== null && $limit <= 1073741824)) {
                return number_format(floor($bytes / 1048576), 0).' MB';
            }

            $gb = $bytes / 1073741824;

            return number_format(floor($gb * 100) / 100, 2).' GB';
        });
    }

    protected function storageLimitGb(): Attribute
    {
        return Attribute::get(function () {
            if ($this->storage_limit !== null && $this->storage_limit <= 1073741824) {
                return number_format(floor($this->storage_limit / 1048576), 0).' MB';
            }

            $gb = $this->storage_limit / 1073741824;

            return number_format($gb, 0).' GB';
        });
    }

    protected function storageUsedPercent(): Attribute
    {
        return Attribute::get(function () {
            if ($this->storage_limit === null) {
                return null;
            }

            if ($this->storage_limit == 0) {
                return 100;
            }

            $percent = $this->storageUsedPercentage();

            // One decimal so 99.7% is not shown as 100%. Cap the rounded
            // value below 100 so 99.95% never displays as "100.0%"; only a
            // team that actually reached the limit gets the integer 100.
            if ($percent >= 100) {
                return '100';
            }

            return number_format(min(99.9, $percent), 1);
        });
    }

    /**
     * Raw storage usage percentage, used by alerts and the dashboard banner.
     */
    public function storageUsedPercentage(): float
    {
        if ($this->storage_limit === null) {
            return 0.0;
        }

        if ($this->storage_limit == 0) {
            return 100.0;
        }

        return ($this->calculateStorageUsed() / $this->storage_limit) * 100;
    }

    /**
     * Link to the place where the owner can buy more storage.
     */
    public function storageUpgradeUrl(): string
    {
        return $this->subscribed()
            ? route('billing-portal')
            : route('subscribe');
    }

    /**
     * Whether the dashboard should show the storage warning banner.
     */
    public function shouldShowStorageAlert(): bool
    {
        return $this->storage_limit !== null
            && $this->storage_alert_dismissed_at === null
            && $this->storageUsedPercentage() >= config('picstome.storage_warning_percent', 95);
    }

    /**
     * Hide the dashboard warning until the plan changes.
     */
    public function dismissStorageAlert(): void
    {
        $this->forceFill(['storage_alert_dismissed_at' => now()])->save();
    }

    /**
     * Send the storage warning email once per plan.
     *
     * The flag is reset only when custom_storage_limit or lifetime_at changes,
     * so freeing space and filling it again on the same plan does not resend.
     */
    public function notifyOwnerWhenStorageAlmostFull(): void
    {
        if ($this->storage_limit === null || $this->storage_limit_notification_sent_at !== null) {
            return;
        }

        // This is a one-shot decision that flips a persistent flag, so it must
        // read fresh bytes instead of the cached display value.
        $used = StorageUsageService::forTeamFresh($this);

        if ($this->storage_limit > 0 && ($used / $this->storage_limit) * 100 < config('picstome.storage_warning_percent', 95)) {
            return;
        }

        $this->forceFill(['storage_limit_notification_sent_at' => now()])->save();

        $this->owner?->notify(
            (new StorageAlmostFull($used, $this->storage_limit, $this->storageUpgradeUrl()))
                ->locale($this->owner->language ?? config('app.locale'))
        );
    }

    protected function hasUnlimitedStorage(): Attribute
    {
        return Attribute::get(fn () => is_null($this->storage_limit));
    }

    protected function storageLimit(): Attribute
    {
        return Attribute::get(function () {
            return $this->custom_storage_limit ?? null;
        });
    }

    protected function hasUnlimitedContracts(): Attribute
    {
        return Attribute::get(function () {
            return is_null($this->monthly_contract_limit);
        });
    }

    public function stripeName()
    {
        return $this->owner->name ?? null;
    }

    public function stripeEmail()
    {
        return $this->owner->email ?? null;
    }

    /**
     * Cached total storage used by all galleries/photos.
     *
     * The value itself is cached for 10 minutes because a single page reads it
     * several times (sidebar indicator, dashboard card, storage alert, the
     * "low space" callout). Writes that move bytes invalidate it through
     * `StorageUsageService::forgetForTeam()` / `forgetForGallery()`.
     *
     * @return int Total bytes used
     */
    public function calculateStorageUsed(): int
    {
        return StorageUsageService::forTeam($this);
    }

    /**
     * Determine if the Stripe model has a given subscription.
     *
     * @param  string  $type
     * @param  string|null  $price
     * @return bool
     */
    public function subscribed($type = 'default', $price = null)
    {
        if ($this->lifetime_at !== null) {
            return true;
        }

        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->valid()) {
            return false;
        }

        return ! $price || $subscription->hasPrice($price);
    }

    /**
     * Whether the team can still store at least one more byte. Unlimited
     * storage (null limit) is always considered available.
     *
     * Reads fresh bytes instead of the cached display value: freeing space and
     * immediately restarting a camera session must work.
     */
    public function hasStorageLeft(): bool
    {
        if ($this->storage_limit === null) {
            return true;
        }

        return StorageUsageService::forTeamFresh($this) < $this->storage_limit;
    }

    /**
     * Whether the team can keep galleries without an expiration date.
     *
     * Only an active subscription grants unlimited retention. Lifetime is
     * deliberately excluded even though `subscribed()` returns true for it:
     * the one-time plan keeps its privileges (unlimited invoices, contracts
     * and payments) but its galleries expire one year after being created.
     *
     * Platform administrators (`PICSTOME_ADMIN_EMAILS`) are the exception:
     * their own teams keep galleries forever, even on lifetime, so operating
     * the service never schedules their data for deletion.
     */
    public function hasUnlimitedRetention(): bool
    {
        if ($this->owner?->isAdministrator()) {
            return true;
        }

        if ($this->lifetime_at !== null) {
            return false;
        }

        $subscription = $this->subscription('default');

        return $subscription !== null && $subscription->valid();
    }

    /**
     * Check if Stripe onboarding is complete for this team.
     */
    public function hasCompletedOnboarding(): bool
    {
        if (FakePaymentService::enabled()) {
            return true;
        }

        return $this->hasStripeAccountOnboarded();
    }

    /**
     * Whether a payment link can offer Bizum. Independent from the booking
     * flags and settings, so payment links keep working when bookings are off.
     */
    public function canAcceptBizumPayments(): bool
    {
        return (bool) $this->bizum_enabled && filled($this->bizum_phone);
    }

    /**
     * Whether a payment link can offer a bank transfer.
     *
     * Enabling it without a holder and an account is treated as not configured:
     * the client would see an empty screen with nowhere to send the money.
     */
    public function canAcceptBankTransfers(): bool
    {
        return (bool) $this->bank_transfer_enabled
            && filled($this->bank_account_holder)
            && filled($this->bank_iban);
    }

    /**
     * Whether the team accepts any payment the client completes outside the
     * app and the photographer confirms by hand.
     */
    public function canAcceptManualPayments(): bool
    {
        return $this->canAcceptBizumPayments() || $this->canAcceptBankTransfers();
    }

    /**
     * Whether the connected account has finished the onboarding in Stripe.
     */
    public function hasStripeAccountOnboarded(): bool
    {
        if ($this->stripe_test_mode) {
            return (bool) $this->stripe_test_onboarded;
        }

        return (bool) $this->stripe_onboarded;
    }

    /**
     * Mark this team as Stripe onboarded.
     */
    public function markOnboarded(): void
    {
        if ($this->stripe_test_mode) {
            $this->update(['stripe_test_onboarded' => true]);

            return;
        }

        $this->update(['stripe_onboarded' => true]);
    }

    /**
     * Dismiss a dashboard setup step for this team.
     */
    public function dismissSetupStep(string $step): void
    {
        $steps = $this->dismissed_setup_steps ?? [];

        if (! in_array($step, $steps)) {
            $steps[] = $step;
            $this->update(['dismissed_setup_steps' => $steps]);
        }
    }

    /**
     * Delete the brand logo and its stored file.
     */
    public function deleteBrandLogo(): void
    {
        $this->deleteBrandAsset('brand_logo_path');
    }

    /**
     * Delete the brand logo icon and its stored file.
     */
    public function deleteBrandLogoIcon(): void
    {
        $this->deleteBrandAsset('brand_logo_icon_path');
    }

    /**
     * Delete the active watermark, both stored assets and reset the type.
     */
    public function deleteBrandWatermark(): void
    {
        if ($this->brand_watermark_path) {
            Storage::disk(config('picstome.disk'))->delete($this->brand_watermark_path);
        }

        $this->update([
            'brand_watermark_path' => null,
            'brand_watermark_text' => null,
            'brand_watermark_font' => null,
            'brand_watermark_size' => null,
            'brand_watermark_type' => 'image',
        ]);
    }

    /**
     * Delete all brand assets for this team.
     */
    public function deleteBrandAssets(): void
    {
        $this->deleteBrandLogo();
        $this->deleteBrandLogoIcon();
        $this->deleteBrandWatermark();
    }

    /**
     * Remove a single brand asset file and clear its column.
     */
    protected function deleteBrandAsset(string $column): void
    {
        if (! $this->{$column}) {
            return;
        }

        Storage::disk(config('picstome.disk'))->delete($this->{$column});

        $this->update([$column => null]);
    }

    /**
     * Delete this team's contracts and their signatures.
     *
     * `deleteAllResources()` removes the whole `teams/{id}` storage prefix, so
     * the PDFs and signature images go with it. Bulk row deletes avoid queueing
     * one `DeleteFromDisk` job per file for a team that is about to disappear.
     */
    public function deleteContracts(): void
    {
        Signature::query()
            ->whereIn('contract_id', $this->contracts()->select('id'))
            ->delete();

        $this->contracts()->delete();
    }

    /**
     * Delete all contract templates for this team.
     */
    public function deleteContractTemplates(): void
    {
        $this->contractTemplates()->delete();
    }

    /**
     * Delete every resource owned by the team, including its storage directory.
     *
     * This is the account-closure path, so it is deliberately aggressive:
     *
     * - Photos and their versions are removed with mass deletes (the version
     *   rows go through the foreign-key cascade) instead of one deletion job
     *   per file. The whole `teams/{id}` prefix is wiped afterwards, so
     *   dispatching a job per object would only add hundreds of thousands of
     *   pointless storage requests for a large library.
     * - Invoices are removed with mass deletes too: the model guards issued
     *   invoices as immutable, and the account owner has been warned that
     *   closing the account destroys its fiscal records.
     * - The FTP account row is removed by `AccountDeletionService` after it
     *   revokes the SFTPGo user.
     */
    public function deleteAllResources(): void
    {
        $this->deleteBrandAssets();
        $this->deleteContracts();
        $this->deleteContractTemplates();
        $this->deleteInvoicingData();

        // Remove archive rows before the galleries: `Gallery::deleting` queues
        // one DeleteGalleryArchive job per archive, and those objects are
        // removed with the storage prefix below anyway.
        GalleryArchive::query()->where('team_id', $this->id)->delete();

        // chunkById instead of cursor(): rows are deleted while iterating, and
        // an unbuffered cursor over the same table can skip rows on MySQL.
        $this->galleries()->chunkById(200, function ($galleries): void {
            foreach ($galleries as $gallery) {
                $gallery->photos()->delete();
                $gallery->delete();
            }
        });

        $this->photoshoots()->delete();
        $this->bioLinks()->delete();
        $this->calculatorState()->delete();

        Storage::disk(config('picstome.disk'))->deleteDirectory($this->storage_path);
    }

    /**
     * Delete invoices, their audit trail, invoice settings, customers and
     * payments.
     *
     * Mass deletes are required here: `Invoice` and `InvoiceEvent` throw a
     * `LogicException` when deleted through the model to protect the fiscal
     * chain. Bulk queries bypass the model events on purpose.
     */
    public function deleteInvoicingData(): void
    {
        // `rectifies_invoice_id` points at the same table. Null it first so a
        // single DELETE statement never has to resolve a self-referencing
        // ON DELETE SET NULL, which MySQL checks row by row.
        Invoice::query()
            ->where('team_id', $this->id)
            ->whereNotNull('rectifies_invoice_id')
            ->update(['rectifies_invoice_id' => null]);

        InvoiceEvent::query()->where('team_id', $this->id)->delete();
        Payment::query()->where('team_id', $this->id)->delete();
        Invoice::query()->where('team_id', $this->id)->delete();

        $this->invoiceSetting()->delete();
        $this->customers()->delete();
    }
}
