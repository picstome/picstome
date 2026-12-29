<?php

namespace App\Models;

use Database\Factories\PhotoFaceScanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Resumable browser-driven analysis state for one photo.
 *
 * A missing row means the current photo version has never been claimed. The
 * browser claims batches with a short lease; if it closes, an expired claim
 * can be picked up by the next resume without losing completed photos.
 */
class PhotoFaceScan extends Model
{
    /** @use HasFactory<PhotoFaceScanFactory> */
    use HasFactory;

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'claimed_until' => 'datetime',
            'completed_at' => 'datetime',
            'attempts' => 'integer',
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
}
