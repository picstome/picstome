<?php

namespace Database\Factories;

use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PhotoFaceScan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PhotoFaceScan>
 */
class PhotoFaceScanFactory extends Factory
{
    public function definition(): array
    {
        return [
            'photo_id' => Photo::factory(),
            'gallery_id' => fn (array $attributes) => Photo::whereKey($attributes['photo_id'])->value('gallery_id')
                ?? Gallery::factory(),
            'status' => PhotoFaceScan::STATUS_DONE,
            'version_key' => '',
            'attempts' => 1,
        ];
    }
}
