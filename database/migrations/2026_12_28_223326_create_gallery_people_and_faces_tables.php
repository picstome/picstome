<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gallery-scoped face recognition: detected faces with embeddings, the
     * people they are grouped into, and the per-photo analysis state used to
     * keep browser scans resumable.
     */
    public function up(): void
    {
        Schema::create('gallery_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gallery_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->unsignedBigInteger('cover_face_id')->nullable();
            $table->timestamps();

            $table->index(['gallery_id', 'position']);
        });

        Schema::create('photo_faces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gallery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('photo_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('gallery_people')->nullOnDelete();
            $table->double('x');
            $table->double('y');
            $table->double('width');
            $table->double('height');
            $table->double('detection_score')->nullable();
            $table->double('quality')->nullable();
            $table->binary('embedding');
            $table->string('model_version', 64);
            $table->boolean('is_ignored')->default(false);
            $table->timestamps();

            $table->index('photo_id');
            $table->index(['gallery_id', 'person_id']);
            $table->index(['person_id', 'photo_id']);
        });

        Schema::create('photo_face_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gallery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('photo_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('pending');
            $table->string('version_key', 64);
            $table->string('claim_token', 64)->nullable();
            $table->dateTime('claimed_until')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('error', 255)->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();

            $table->index(['gallery_id', 'status']);
            $table->index('claim_token');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('photo_face_scans');
        Schema::dropIfExists('photo_faces');
        Schema::dropIfExists('gallery_people');
    }
};
