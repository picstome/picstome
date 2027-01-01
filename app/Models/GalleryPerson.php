<?php

namespace App\Models;

use Database\Factories\GalleryPersonFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A gallery-scoped group of faces that belong to the same person.
 *
 * People are never shared across galleries: each gallery clusters its own
 * faces, and the optional name is only a label chosen by the photographer.
 * A person can also be linked to a team client; the client name is then the
 * canonical label while `name` remains as a custom fallback.
 */
class GalleryPerson extends Model
{
    /** @use HasFactory<GalleryPersonFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'cover_face_id' => 'integer',
            'customer_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Gallery, $this>
     */
    public function gallery(): BelongsTo
    {
        return $this->belongsTo(Gallery::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<PhotoFace, $this>
     */
    public function faces(): HasMany
    {
        return $this->hasMany(PhotoFace::class, 'person_id');
    }

    /**
     * @return BelongsTo<PhotoFace, $this>
     */
    public function coverFace(): BelongsTo
    {
        return $this->belongsTo(PhotoFace::class, 'cover_face_id');
    }

    /**
     * Label shown in the UI. Unnamed groups keep a stable gallery number so
     * clients can still refer to them before the photographer names them.
     */
    public function displayName(): string
    {
        if ($this->customer_id !== null && filled($this->customer?->name)) {
            return $this->customer->name;
        }

        if (filled($this->name)) {
            return $this->name;
        }

        return __('Person :number', ['number' => $this->position ?: $this->id]);
    }

    /**
     * Pick a cover face among the current non-ignored faces, preferring the
     * sharpest/largest detection. Returns null when the person has no faces.
     */
    public function refreshCover(): ?PhotoFace
    {
        $face = $this->faces()
            ->where('is_ignored', false)
            ->orderByRaw('COALESCE(quality, 0) DESC')
            ->orderByDesc('width')
            ->orderBy('id')
            ->first();

        $this->forceFill(['cover_face_id' => $face?->id])->save();

        return $face;
    }

    /**
     * Re-number positions after a deletion so unnamed labels stay compact.
     */
    public static function reposition(Gallery $gallery): void
    {
        $position = 1;

        $gallery->people()
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'position'])
            ->each(function (GalleryPerson $person) use (&$position): void {
                if ($person->position !== $position) {
                    $person->forceFill(['position' => $position])->saveQuietly();
                }
                $position++;
            });
    }

    /**
     * Cover faces for the gallery's people keyed by person id, without a
     * query per card.
     *
     * @param  Collection<int, GalleryPerson>  $people
     */
    public static function coverFacesFor(Collection $people): void
    {
        $faceIds = $people->pluck('cover_face_id')->filter()->unique()->values();

        if ($faceIds->isEmpty()) {
            $people->each(fn (GalleryPerson $person) => $person->setRelation('coverFace', null));

            return;
        }

        $faces = PhotoFace::query()
            ->with('photo')
            ->where('is_ignored', false)
            ->whereKey($faceIds->all())
            ->get()
            ->keyBy('id');

        $people->each(fn (GalleryPerson $person) => $person->setRelation('coverFace', $faces->get($person->cover_face_id)));
    }
}
