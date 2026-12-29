<?php

namespace App\Models;

use Database\Factories\PhotoFaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One detected face in a photo.
 *
 * Coordinates are normalised (0..1) relative to the photo's displayed image,
 * so the UI can crop the face from any thumbnail size. The embedding is a
 * packed float32 vector produced by the browser scanner; it is not exposed in
 * serialized model output.
 */
class PhotoFace extends Model
{
    /** @use HasFactory<PhotoFaceFactory> */
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['embedding'];

    protected function casts(): array
    {
        return [
            'x' => 'float',
            'y' => 'float',
            'width' => 'float',
            'height' => 'float',
            'detection_score' => 'float',
            'quality' => 'float',
            'is_ignored' => 'boolean',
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
     * @return BelongsTo<Photo, $this>
     */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }

    /**
     * @return BelongsTo<GalleryPerson, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(GalleryPerson::class, 'person_id');
    }

    /**
     * Raw packed little-endian float32 embedding.
     */
    public function embeddingBytes(): string
    {
        $value = $this->getRawOriginal('embedding') ?? $this->attributes['embedding'] ?? '';

        return is_string($value) ? $value : '';
    }

    public function embeddingBase64(): string
    {
        return base64_encode($this->embeddingBytes());
    }
}
