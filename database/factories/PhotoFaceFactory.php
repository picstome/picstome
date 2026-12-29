<?php

namespace Database\Factories;

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PhotoFace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PhotoFace>
 */
class PhotoFaceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'photo_id' => Photo::factory(),
            'gallery_id' => fn (array $attributes) => Photo::whereKey($attributes['photo_id'])->value('gallery_id')
                ?? Gallery::factory(),
            'person_id' => null,
            'x' => 0.2,
            'y' => 0.2,
            'width' => 0.2,
            'height' => 0.2,
            'detection_score' => 0.9,
            'quality' => 0.9,
            'embedding' => self::packVector(array_fill(0, (int) config('faces.embedding_dimensions', 128), 0.0)),
            'model_version' => (string) config('faces.model_version'),
            'is_ignored' => false,
        ];
    }

    /**
     * Store a unit-length embedding built from the given values.
     *
     * @param  list<float>  $vector
     */
    public function withEmbedding(array $vector): static
    {
        $length = (int) config('faces.embedding_dimensions', 128);
        $vector = array_pad(array_slice($vector, 0, $length), $length, 0.0);
        $norm = sqrt(array_sum(array_map(fn (float $value) => $value * $value, $vector))) ?: 1.0;

        return $this->state([
            'embedding' => self::packVector(array_map(fn (float $value) => $value / $norm, $vector)),
        ]);
    }

    /**
     * @param  list<float>  $vector
     */
    public static function packVector(array $vector): string
    {
        return pack('g*', ...$vector);
    }
}
