<?php

namespace App\Models;

use App\Traits\FormatsFileSize;
use Carbon\CarbonImmutable;
use Database\Factories\PhotoshootFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Working folder of a session: galleries, contracts and payment links.
 *
 * It is usually created from a booking when the payment is confirmed, so
 * `starts_at`/`ends_at` mirror the booking's time. A photoshoot created by
 * hand from the panel has no time of its own and keeps both columns null.
 *
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property string $customer_name
 * @property string|null $customer_email
 * @property CarbonImmutable|null $date
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property int|null $price
 * @property string|null $location
 * @property string|null $comment
 * @property int|null $customer_id
 * @property-read Booking|null $booking
 */
class Photoshoot extends Model
{
    /** @use HasFactory<PhotoshootFactory> */
    use FormatsFileSize, HasFactory;

    protected $guarded = [];

    protected function casts()
    {
        return [
            'date' => 'datetime',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'price' => 'integer',
        ];
    }

    /**
     * Default title of a session created from a booking or a payment link.
     *
     * The product alone repeats for every client, which makes the sessions
     * list hard to scan. The client name first identifies the job; the product
     * or payment description follows after a hyphen.
     */
    public static function defaultName(?string $customerName, ?string $productName): string
    {
        return trim(trim((string) $customerName).' - '.trim((string) $productName), ' -');
    }

    /**
     * The booking that produced this photoshoot, when there is one.
     *
     * A photoshoot can also be created by hand from the panel, so the relation
     * is optional. The agenda and the session page use it to link both ways.
     */
    public function booking(): HasOne
    {
        return $this->hasOne(Booking::class);
    }

    /**
     * Time range of the session for lists and badges.
     *
     * `starts_at`/`ends_at` are stored in UTC like the rest of the app, so they
     * are rendered in the photoshoot's timezone (falling back to the app one)
     * instead of showing a raw UTC clock. Returns null when the photoshoot came
     * from the panel and has no time of its own.
     */
    public function timeRange(): ?string
    {
        if ($this->starts_at === null || $this->ends_at === null) {
            return null;
        }

        $booking = $this->booking;

        /** @var string $timezone */
        $timezone = $booking !== null ? $booking->timezone : config('app.timezone');

        return $this->starts_at->setTimezone($timezone)->format('H:i')
            .' - '.$this->ends_at->setTimezone($timezone)->format('H:i');
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function galleries()
    {
        return $this->hasMany(Gallery::class);
    }

    /**
     * Newest gallery of the photoshoot that contains at least one image.
     * Older galleries are used as fallback when the newest ones are empty.
     */
    public function latestGalleryWithImages(): HasOne
    {
        return $this->hasOne(Gallery::class)->ofMany(
            ['id' => 'max'],
            fn (Builder $query) => $query->whereHas(
                'photos',
                fn (Builder $query) => $query->images(),
            ),
        );
    }

    /**
     * Every photo across the galleries of the photoshoot, used for counters.
     */
    public function photos(): HasManyThrough
    {
        return $this->hasManyThrough(Photo::class, Gallery::class);
    }

    public function contracts()
    {
        return $this->hasMany(Contract::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function deleteGalleries()
    {
        $this->galleries()->cursor()->each(
            fn (Gallery $gallery) => $gallery->deletePhotos()->delete()
        );

        return $this;
    }

    public function getTotalStorageSize()
    {
        return $this->galleries()
            ->with('photos')
            ->get()
            ->sum(function ($gallery) {
                return $gallery->photos->sum('size');
            });
    }

    public function getFormattedStorageSize()
    {
        return $this->formatFileSize($this->getTotalStorageSize());
    }

    public function getTotalPhotosCount()
    {
        return $this->galleries()
            ->withCount('photos')
            ->get()
            ->sum('photos_count');
    }

    protected function formattedDate(): Attribute
    {
        return Attribute::get(function () {
            return $this->date?->format('Y-m-d');
        });
    }
}
