<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Covering indexes for the People tab:
     * - grouped face/photo counts per gallery person,
     * - filtering photos by one or more people,
     * - checking a photo's non-ignored faces from the photo side.
     */
    public function up(): void
    {
        Schema::table('photo_faces', function (Blueprint $table) {
            $table->index(
                ['gallery_id', 'is_ignored', 'person_id', 'photo_id'],
                'photo_faces_gallery_person_index',
            );
            $table->index(
                ['person_id', 'is_ignored', 'photo_id'],
                'photo_faces_person_photo_index',
            );
            $table->index(
                ['photo_id', 'is_ignored', 'person_id'],
                'photo_faces_photo_person_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('photo_faces', function (Blueprint $table) {
            $table->dropIndex('photo_faces_gallery_person_index');
            $table->dropIndex('photo_faces_person_photo_index');
            $table->dropIndex('photo_faces_photo_person_index');
        });
    }
};
