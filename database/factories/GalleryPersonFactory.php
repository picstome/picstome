<?php

namespace Database\Factories;

use App\Models\Gallery;
use App\Models\GalleryPerson;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GalleryPerson>
 */
class GalleryPersonFactory extends Factory
{
    public function definition(): array
    {
        return [
            'gallery_id' => Gallery::factory(),
            'name' => null,
            'position' => 1,
        ];
    }
}
