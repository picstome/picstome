<?php

use App\Exceptions\GalleryUploadException;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use App\Services\GalleryUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('s3');

    config(['livewire.temporary_file_upload.disk' => 's3']);

    // Same fake signer as the web uploader tests: never reaches AWS.
    $this->app->instance(GenerateSignedUploadUrl::class, new class extends GenerateSignedUploadUrl
    {
        public function forS3($file, $visibility = 'private')
        {
            $name = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded($file);

            return [
                'path' => TemporaryUploadedFile::signPath($name),
                'url' => 'https://bucket.test/livewire-tmp/'.$name,
                'headers' => ['Host' => ['bucket.test'], 'Content-Type' => $file->getMimeType()],
            ];
        }
    });
});

it('requires authentication', function () {
    $this->postJson('/api/v1/photos/sign')->assertUnauthorized();
});

describe('with a sync token', function () {
    beforeEach(function () {
        $this->user = User::factory()->withPersonalTeam()->create();
        $this->team = $this->user->currentTeam;
        $this->gallery = Gallery::factory()->for($this->team)->create();

        Sanctum::actingAs($this->user, ['sync']);
    });

    it('signs a direct upload for a 4 GB video', function () {
        $response = $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) $this->gallery->ulid,
            'filename' => 'clip.mp4',
            'size' => 4 * 1024 * 1024 * 1024,
            'hash' => str_repeat('a', 64),
        ]);

        $response->assertOk()
            ->assertJsonPath('unchanged', false)
            ->assertJsonPath('direct', true)
            ->assertJsonPath('method', 'PUT')
            ->assertJsonPath('headers.Content-Type', 'video/mp4')
            ->assertJsonMissingPath('headers.Host')
            ->assertJsonStructure(['url', 'path'])
            ->assertJson(fn ($json) => $json->where('expires_in', fn ($value) => $value > 0)->etc());

        $key = TemporaryUploadedFile::extractPathFromSignedPath($response->json('path'));

        expect($key)->not->toBeFalse()
            ->and($key)->toEndWith('.mp4')
            ->and($key)->toContain('-meta'.str_replace('/', '_', base64_encode('clip.mp4')).'-');
    });

    it('strips directories from the filename before embedding it in the signed path', function () {
        $response = $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) $this->gallery->ulid,
            'filename' => '../../x/evil.mp4',
            'size' => 100,
            'hash' => str_repeat('a', 64),
        ])->assertOk();

        $key = TemporaryUploadedFile::extractPathFromSignedPath($response->json('path'));

        expect($key)->not->toBeFalse()
            ->and($key)->not->toContain('..')
            ->and($key)->not->toContain('/x/');

        // Decode the original name the same way Livewire does.
        $originalName = base64_decode(
            (string) head(explode('-', (string) last(explode('-meta', str((string) $key)->replace('_', '/')))))
        );

        expect($originalName)->toBe('evil.mp4');
    });

    it('answers unchanged without signing when the same name and hash exist', function () {
        $hash = str_repeat('b', 64);

        $photo = Photo::factory()->for($this->gallery)->create([
            'name' => 'photo1.jpg',
            'source_name' => 'photo1.jpg',
        ]);
        $photo->forceFill(['hash' => $hash])->save();

        $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) $this->gallery->ulid,
            'filename' => 'photo1.jpg',
            'size' => 1024,
            'hash' => strtoupper($hash),
        ])->assertOk()
            ->assertJsonPath('unchanged', true)
            ->assertJsonPath('id', (string) $photo->id)
            ->assertJsonMissingPath('url');
    });

    it('signs when the name exists but the hash differs', function () {
        $photo = Photo::factory()->for($this->gallery)->create([
            'name' => 'photo1.jpg',
            'source_name' => 'photo1.jpg',
        ]);
        $photo->forceFill(['hash' => str_repeat('c', 64)])->save();

        $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) $this->gallery->ulid,
            'filename' => 'photo1.jpg',
            'size' => 1024,
            'hash' => str_repeat('d', 64),
        ])->assertOk()
            ->assertJsonPath('unchanged', false)
            ->assertJsonPath('direct', true);
    });

    it('refuses to sign a new version when file versions are disabled', function () {
        config(['picstome.file_versions_enabled' => false]);

        $photo = Photo::factory()->for($this->gallery)->create([
            'name' => 'photo1.jpg',
            'source_name' => 'photo1.jpg',
        ]);
        $photo->forceFill(['hash' => str_repeat('c', 64)])->save();

        $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) $this->gallery->ulid,
            'filename' => 'photo1.jpg',
            'size' => 1024,
            'hash' => str_repeat('d', 64),
        ])->assertStatus(422)
            ->assertJsonPath('code', GalleryUploadException::VERSIONS_DISABLED);
    });

    it('answers direct false when uploads are not on S3', function () {
        config(['livewire.temporary_file_upload.disk' => null]);

        $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) $this->gallery->ulid,
            'filename' => 'clip.mp4',
            'size' => 100,
            'hash' => str_repeat('e', 64),
        ])->assertOk()->assertExactJson(['unchanged' => false, 'direct' => false]);
    });

    it('refuses to sign files that break the upload rules', function (string $name, int $size, int $status, string $code) {
        $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) $this->gallery->ulid,
            'filename' => $name,
            'size' => $size,
            'hash' => str_repeat('f', 64),
        ])->assertStatus($status)->assertJsonPath('code', $code);
    })->with([
        'unsupported type' => ['evil.exe', 100, 422, 'unsupported_type'],
        'over 5 GB' => ['clip.mp4', GalleryUploadService::MAX_FILE_BYTES + 1, 413, 'file_too_large'],
    ]);

    it('refuses to sign when the team has no storage left', function () {
        $this->team->update(['custom_storage_limit' => 0]);

        $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) $this->gallery->ulid,
            'filename' => 'clip.mp4',
            'size' => 100,
            'hash' => str_repeat('a', 64),
        ])->assertStatus(413)->assertJsonPath('code', 'storage_quota_exceeded');
    });

    it('rejects a missing or invalid hash', function (array $payload) {
        $this->postJson('/api/v1/photos/sign', $payload + [
            'gallery_id' => (string) $this->gallery->ulid,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'validation_error')
            ->assertJsonValidationErrors('hash');
    })->with([
        'missing' => [['filename' => 'clip.mp4', 'size' => 100]],
        'not a sha256' => [['filename' => 'clip.mp4', 'size' => 100, 'hash' => 'nope']],
    ]);

    it('returns 404 for an unknown gallery', function () {
        $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) str()->ulid(),
            'filename' => 'clip.mp4',
            'size' => 100,
            'hash' => str_repeat('a', 64),
        ])->assertNotFound()->assertJsonPath('code', 'unknown_gallery');
    });

    it('denies signing to another team gallery', function () {
        $otherGallery = Gallery::factory()->create();

        $this->postJson('/api/v1/photos/sign', [
            'gallery_id' => (string) $otherGallery->ulid,
            'filename' => 'clip.mp4',
            'size' => 100,
            'hash' => str_repeat('a', 64),
        ])->assertForbidden()->assertJsonPath('code', 'not_member');
    });
});
