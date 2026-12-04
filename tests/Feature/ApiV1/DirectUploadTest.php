<?php

use App\Events\PhotoAdded;
use App\Exceptions\GalleryUploadException;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\User;
use App\Services\ExternalPhotoUploadService;
use App\Services\GalleryUploadService;
use App\Support\PendingDirectUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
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

it('requires authentication to complete an upload', function () {
    $this->postJson('/api/v1/photos/complete', [
        'gallery_id' => (string) str()->ulid(),
        'path' => 'deadbeef:livewire-tmp/file.mp4',
        'size' => 100,
        'hash' => str_repeat('a', 64),
    ])->assertUnauthorized();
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

describe('complete', function () {
    beforeEach(function () {
        $this->user = User::factory()->withPersonalTeam()->create();
        $this->team = $this->user->currentTeam;
        $this->gallery = Gallery::factory()->for($this->team)->create();

        Sanctum::actingAs($this->user, ['sync']);
    });

    /**
     * Put a file in Livewire's temporary area as the client's PUT would and
     * return the signed path `sign` hands out for it.
     */
    function putApiDirectUpload(string $name, string $contents): string
    {
        $hashName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(new PendingDirectUpload($name));
        FileUploadConfiguration::storage()->put(FileUploadConfiguration::path($hashName), $contents);

        return TemporaryUploadedFile::signPath($hashName);
    }

    it('registers a video uploaded straight to S3', function () {
        Event::fake([PhotoAdded::class]);

        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 1000);
        $hash = hash('sha256', $video);
        $path = putApiDirectUpload('clip.mp4', $video);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video),
            'hash' => $hash,
        ])->assertCreated()
            ->assertJsonPath('filename', 'clip.mp4')
            ->assertJsonPath('hash', $hash)
            ->assertJsonPath('version_count', 1)
            ->assertJsonStructure(['id', 'rev', 'version_count']);

        $photo = $this->gallery->photos()->sole();

        expect($photo->name)->toBe('clip.mp4')
            ->and($photo->path)->toEndWith('-clip.mp4')
            ->and(Storage::disk('s3')->get($photo->path))->toBe($video)
            ->and($photo->hash)->toBe($hash)
            ->and($photo->hash_algo)->toBe('sha256')
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);

        Event::assertDispatched(PhotoAdded::class);
    });

    it('stores the client hash without recomputing it', function () {
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('x', 100);
        $hash = str_repeat('1', 64);
        $path = putApiDirectUpload('clip.mp4', $video);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video),
            'hash' => $hash,
        ])->assertCreated()->assertJsonPath('hash', $hash);

        expect($this->gallery->photos()->sole()->hash)->toBe($hash)
            ->and($hash)->not->toBe(hash('sha256', $video));
    });

    it('answers 200 without a new version when the same name and hash exist', function () {
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 10);
        $hash = hash('sha256', $video);

        $photo = Photo::factory()->for($this->gallery)->create([
            'name' => 'clip.mp4',
            'source_name' => 'clip.mp4',
            'version_count' => 1,
        ]);
        $photo->forceFill(['hash' => $hash])->save();

        $path = putApiDirectUpload('clip.mp4', $video);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video),
            'hash' => strtoupper($hash),
        ])->assertOk()
            ->assertJsonPath('id', (string) $photo->id)
            ->assertJsonPath('version_count', 1);

        expect($this->gallery->photos()->count())->toBe(1)
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);
    });

    it('creates a new version when the name exists with a different hash', function () {
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 10);

        $photo = Photo::factory()->for($this->gallery)->create([
            'name' => 'clip.mp4',
            'source_name' => 'clip.mp4',
            'version_count' => 1,
        ]);
        $photo->forceFill(['hash' => str_repeat('b', 64)])->save();

        $path = putApiDirectUpload('clip.mp4', $video);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video),
            'hash' => str_repeat('c', 64),
        ])->assertCreated()
            ->assertJsonPath('id', (string) $photo->id)
            ->assertJsonPath('version_count', 2);
    });

    it('rejects a file whose size does not match the client copy', function () {
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 10);
        $path = putApiDirectUpload('clip.mp4', $video);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video) + 10,
            'hash' => hash('sha256', $video),
        ])->assertStatus(422)->assertJsonPath('code', 'upload_integrity_error');

        expect($this->gallery->photos()->count())->toBe(0)
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);
    });

    it('rejects a tampered temporary path', function () {
        $path = putApiDirectUpload('clip.mp4', "\x00\x00\x00\x18ftypmp42");

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => 'deadbeef:'.explode(':', $path, 2)[1],
            'size' => 8,
            'hash' => str_repeat('a', 64),
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_upload');

        expect($this->gallery->photos()->count())->toBe(0);
    });

    it('rejects a signed path whose object was never uploaded', function () {
        FileUploadConfiguration::storage();

        $hashName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(new PendingDirectUpload('clip.mp4'));

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => TemporaryUploadedFile::signPath($hashName),
            'size' => 100,
            'hash' => str_repeat('a', 64),
        ])->assertStatus(422)->assertJsonPath('code', 'upload_missing');
    });

    it('rejects bytes that are not a readable video and deletes the temporary object', function () {
        $bytes = '<html>not a video</html>';
        $path = putApiDirectUpload('clip.mp4', $bytes);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($bytes),
            'hash' => hash('sha256', $bytes),
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_video');

        expect($this->gallery->photos()->count())->toBe(0)
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);
    });

    it('rejects the upload when the team has no storage left', function () {
        $this->team->update(['custom_storage_limit' => 1]);

        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 10);
        $path = putApiDirectUpload('clip.mp4', $video);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video),
            'hash' => hash('sha256', $video),
        ])->assertStatus(413)->assertJsonPath('code', 'storage_quota_exceeded');

        expect($this->gallery->photos()->count())->toBe(0)
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);
    });

    it('rejects completing when uploads are not on S3', function () {
        $video = "\x00\x00\x00\x18ftypmp42";
        $path = putApiDirectUpload('clip.mp4', $video);

        config(['livewire.temporary_file_upload.disk' => null]);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video),
            'hash' => str_repeat('a', 64),
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_upload');
    });

    it('denies completing to another team gallery', function () {
        $otherGallery = Gallery::factory()->create();
        $path = putApiDirectUpload('clip.mp4', "\x00\x00\x00\x18ftypmp42");

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $otherGallery->ulid,
            'path' => $path,
            'size' => 8,
            'hash' => str_repeat('a', 64),
        ])->assertForbidden()->assertJsonPath('code', 'not_member');
    });

    it('rejects a missing hash', function () {
        $video = "\x00\x00\x00\x18ftypmp42";
        $path = putApiDirectUpload('clip.mp4', $video);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video),
        ])->assertStatus(422)
            ->assertJsonPath('code', 'validation_error')
            ->assertJsonValidationErrors('hash');
    });

    it('rejects bytes that are not a readable image and deletes the temporary object', function () {
        $bytes = '<html>not an image</html>';
        $path = putApiDirectUpload('photo.jpg', $bytes);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($bytes),
            'hash' => hash('sha256', $bytes),
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_image');

        expect($this->gallery->photos()->count())->toBe(0)
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);
    });

    it('reports a storage failure when the file cannot be moved', function () {
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 10);
        $path = putApiDirectUpload('clip.mp4', $video);

        $this->partialMock(ExternalPhotoUploadService::class, function ($mock) {
            $mock->shouldReceive('register')
                ->once()
                ->andThrow(new RuntimeException('Could not store the uploaded photo in S3.'));
        });

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video),
            'hash' => hash('sha256', $video),
        ])->assertStatus(503)->assertJsonPath('code', 'storage_error');

        expect($this->gallery->photos()->count())->toBe(0)
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);
    });

    it('returns 404 for an unknown gallery', function () {
        $path = putApiDirectUpload('clip.mp4', "\x00\x00\x00\x18ftypmp42");

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) str()->ulid(),
            'path' => $path,
            'size' => 8,
            'hash' => str_repeat('a', 64),
        ])->assertNotFound()->assertJsonPath('code', 'unknown_gallery');
    });

    it('rejects a new version when file versions are disabled', function () {
        config(['picstome.file_versions_enabled' => false]);

        $photo = Photo::factory()->for($this->gallery)->create([
            'name' => 'clip.mp4',
            'source_name' => 'clip.mp4',
            'version_count' => 1,
        ]);
        $photo->forceFill(['hash' => str_repeat('b', 64)])->save();

        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 10);
        $path = putApiDirectUpload('clip.mp4', $video);

        $this->postJson('/api/v1/photos/complete', [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => $path,
            'size' => strlen($video),
            'hash' => str_repeat('c', 64),
        ])->assertStatus(422)->assertJsonPath('code', GalleryUploadException::VERSIONS_DISABLED);

        expect(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);
    });

    it('rejects an invalid size or gallery id', function (array $payload) {
        $this->postJson('/api/v1/photos/complete', $payload + [
            'gallery_id' => (string) $this->gallery->ulid,
            'path' => 'deadbeef:livewire-tmp/file.mp4',
            'size' => 100,
            'hash' => str_repeat('a', 64),
        ])->assertStatus(422)->assertJsonPath('code', 'validation_error');
    })->with([
        'size 0' => [['size' => 0]],
        'not a ulid' => [['gallery_id' => 'not-a-ulid']],
    ]);
});
