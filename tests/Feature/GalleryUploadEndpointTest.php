<?php

use App\Events\PhotoAdded;
use App\Exceptions\GalleryUploadException;
use App\Models\Gallery;
use App\Models\Photo;
use App\Models\PhotoVersion;
use App\Models\User;
use App\Services\GalleryUploadService;
use App\Support\PendingDirectUpload;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('s3');

    $this->user = User::factory()->withPersonalTeam()->create();
    $this->team = $this->user->currentTeam;
});

it('stores an uploaded file and returns its processing status', function () {
    Queue::fake();
    Event::fake(PhotoAdded::class);

    $gallery = Gallery::factory()->for($this->team)->create();

    $response = $this->actingAs($this->user)->post(
        route('galleries.uploads.store', $gallery),
        ['file' => UploadedFile::fake()->image('photo1.jpg')],
        ['Accept' => 'application/json'],
    );

    $response->assertOk()
        ->assertJsonPath('status', Photo::STATUS_PENDING)
        ->assertJsonStructure(['photo_id', 'status', 'remaining_storage_bytes']);

    $photo = $gallery->photos()->sole();

    expect($photo->id)->toBe($response->json('photo_id'))
        ->and(Storage::disk('s3')->exists($photo->path))->toBeTrue();

    Event::assertDispatched(PhotoAdded::class);
});

it('creates a new version for a duplicate name', function () {
    Event::fake(PhotoAdded::class);

    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create([
        'name' => 'photo1.jpg',
        'source_name' => 'photo1.jpg',
        'path' => 'old/photo1.jpg',
        'version_count' => 1,
    ]);

    $this->actingAs($this->user)->post(
        route('galleries.uploads.store', $gallery),
        ['file' => UploadedFile::fake()->image('photo1.jpg')],
        ['Accept' => 'application/json'],
    )->assertOk();

    expect($gallery->photos()->count())->toBe(1)
        ->and($photo->fresh()->version_count)->toBe(2)
        ->and(PhotoVersion::where('photo_id', $photo->id)->count())->toBe(1);
});

it('replaces the current version when asked', function () {
    Event::fake(PhotoAdded::class);

    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create([
        'name' => 'photo1.jpg',
        'source_name' => 'photo1.jpg',
        'path' => 'old/current.jpg',
        'size' => 1024,
        'version_count' => 1,
    ]);
    PhotoVersion::factory()->for($photo)->create(['version_number' => 1, 'path' => 'old/history.jpg']);

    $this->actingAs($this->user)->post(
        route('galleries.uploads.store', $gallery),
        ['file' => UploadedFile::fake()->image('photo1.jpg'), 'action' => 'replace'],
        ['Accept' => 'application/json'],
    )->assertOk();

    expect($gallery->photos()->count())->toBe(1)
        ->and($photo->fresh()->version_count)->toBe(1)
        ->and($photo->fresh()->path)->toBe('old/current.jpg');
});

it('returns a validation error for unsupported extensions', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user)->post(
        route('galleries.uploads.store', $gallery),
        ['file' => UploadedFile::fake()->create('evil.exe', 100)],
        ['Accept' => 'application/json'],
    )->assertUnprocessable();

    expect($gallery->photos()->count())->toBe(0);
});

it('rejects pdfs whose content is not a pdf', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user)->post(
        route('galleries.uploads.store', $gallery),
        ['file' => UploadedFile::fake()->createWithContent('composite.pdf', '<html>not a pdf</html>')],
        ['Accept' => 'application/json'],
    )->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_pdf');

    expect($gallery->photos()->count())->toBe(0);
});

it('returns 413 when the team has no storage left', function () {
    $this->team->update(['custom_storage_limit' => 0]);

    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user)->post(
        route('galleries.uploads.store', $gallery),
        ['file' => UploadedFile::fake()->image('photo1.jpg')],
        ['Accept' => 'application/json'],
    )->assertStatus(413)
        ->assertJsonPath('code', 'storage_quota');

    expect($gallery->photos()->count())->toBe(0);
});

it('lists the selected names that already exist in the gallery', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    Photo::factory()->for($gallery)->create(['name' => 'photo1.jpg']);
    Photo::factory()->for($gallery)->create(['name' => 'a_id_.jpg']);

    $this->actingAs($this->user)->postJson(
        route('galleries.uploads.check', $gallery),
        ['names' => ['photo1.jpg', 'photo2.jpg', 'a`id`.jpg', 'photo1.jpg']],
    )->assertOk()
        ->assertJsonPath('duplicates', ['photo1.jpg', 'a`id`.jpg'])
        ->assertJsonStructure(['duplicates', 'remaining_storage_bytes', 'extensions']);
});

it('returns statuses only for photos in the current gallery', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create(['status' => Photo::STATUS_WARMING]);
    $other = Photo::factory()->for(Gallery::factory())->create(['status' => Photo::STATUS_PROCESSING]);

    $this->actingAs($this->user)->getJson(
        route('galleries.uploads.status', [$gallery, 'ids' => [$photo->id, $other->id]]),
    )->assertOk()
        ->assertJsonPath('statuses.'.$photo->id, Photo::STATUS_WARMING)
        ->assertJsonMissingPath('statuses.'.$other->id);
});

it('forbids uploads to another team gallery', function () {
    $gallery = Gallery::factory()->for($this->team)->create();
    $stranger = User::factory()->withPersonalTeam()->create();

    $this->actingAs($stranger)->post(
        route('galleries.uploads.store', $gallery),
        ['file' => UploadedFile::fake()->image('photo1.jpg')],
        ['Accept' => 'application/json'],
    )->assertForbidden();

    $this->actingAs($stranger)->postJson(
        route('galleries.uploads.check', $gallery),
        ['names' => ['photo1.jpg']],
    )->assertForbidden();

    expect($gallery->photos()->count())->toBe(0);
});

it('renders the persistent upload dock in the app layout', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user)
        ->get(route('galleries.show', $gallery))
        ->assertOk()
        ->assertSee('data-test="upload-dock"', false)
        ->assertSee('data-test="upload-dock-chip"', false)
        ->assertSee('data-test="upload-dock-retry-all"', false)
        ->assertSee('window.PicstomeUploadsConfig', false)
        ->assertSee('data-gallery-id="'.$gallery->id.'"', false)
        ->assertSee('Drop files to upload')
        ->assertDontSee('multiFileUploader', false);
});

it('renders the dock on the dashboard', function () {
    $this->actingAs($this->user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-test="upload-dock"', false);
});

it('renders the retry all notice in Spanish', function () {
    $this->user->update(['language' => 'es']);

    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user)
        ->get(route('galleries.show', $gallery))
        ->assertOk()
        ->assertSee('Reintentar todos')
        ->assertSee('Esperando para reintentar...');
});

it('stores a regular HTTP upload when Livewire uses an S3 temporary disk', function () {
    Storage::fake('s3');
    config(['livewire.temporary_file_upload.disk' => 's3']);

    expect(FileUploadConfiguration::isUsingS3())->toBeTrue();

    $gallery = Gallery::factory()->for($this->team)->create();

    $this->actingAs($this->user)->post(
        route('galleries.uploads.store', $gallery),
        ['file' => UploadedFile::fake()->image('photo1.jpg')],
        ['Accept' => 'application/json'],
    )->assertOk();

    $photo = $gallery->photos()->sole();

    expect(Storage::disk('s3')->exists($photo->path))->toBeTrue();
});

it('replaces a version from a regular HTTP upload when Livewire uses an S3 temporary disk', function () {
    Storage::fake('s3');
    config(['livewire.temporary_file_upload.disk' => 's3']);

    $gallery = Gallery::factory()->for($this->team)->create();
    $photo = Photo::factory()->for($gallery)->create([
        'name' => 'photo1.jpg',
        'source_name' => 'photo1.jpg',
        'path' => 'old/current.jpg',
        'size' => 1024,
        'version_count' => 1,
    ]);

    $this->actingAs($this->user)->post(
        route('galleries.uploads.store', $gallery),
        ['file' => UploadedFile::fake()->image('photo1.jpg'), 'action' => 'replace'],
        ['Accept' => 'application/json'],
    )->assertOk();

    expect($photo->fresh()->path)->toBe('old/current.jpg')
        ->and(Storage::disk('s3')->exists('old/current.jpg'))->toBeTrue();
});

describe('direct S3 uploads', function () {
    beforeEach(function () {
        config(['livewire.temporary_file_upload.disk' => 's3']);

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

    /**
     * Put a file in Livewire's temporary area (the S3 bucket in production,
     * Livewire's fake disk in tests) as the browser would, and return
     * the signed path the sign endpoint hands out for it.
     */
    function putDirectUpload(string $name, string $contents): string
    {
        $hashName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(new PendingDirectUpload($name));
        FileUploadConfiguration::storage()->put(FileUploadConfiguration::path($hashName), $contents);

        return TemporaryUploadedFile::signPath($hashName);
    }

    it('signs a direct S3 upload without the Host header', function () {
        $gallery = Gallery::factory()->for($this->team)->create();

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.sign', $gallery),
            ['name' => 'clip.mp4', 'size' => 4 * 1024 * 1024 * 1024],
        )->assertOk()
            ->assertJsonPath('direct', true)
            ->assertJsonPath('headers.Content-Type', 'video/mp4')
            ->assertJsonMissingPath('headers.Host')
            ->assertJsonStructure(['path', 'url']);
    });

    it('tells the uploader to post the file when uploads are not on S3', function () {
        config(['livewire.temporary_file_upload.disk' => null]);
        $gallery = Gallery::factory()->for($this->team)->create();

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.sign', $gallery),
            ['name' => 'clip.mp4', 'size' => 100],
        )->assertOk()->assertExactJson(['direct' => false]);
    });

    it('refuses to sign files that break the upload rules', function (string $name, int $size, int $status, string $code) {
        $gallery = Gallery::factory()->for($this->team)->create();

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.sign', $gallery),
            ['name' => $name, 'size' => $size],
        )->assertStatus($status)->assertJsonPath('code', $code);
    })->with([
        'unsupported type' => ['evil.exe', 100, 422, 'unsupported_type'],
        'over 5 GB' => ['clip.mp4', GalleryUploadService::MAX_FILE_BYTES + 1, 413, 'file_too_large'],
    ]);

    it('refuses to sign when the team has no storage left', function () {
        $this->team->update(['custom_storage_limit' => 0]);
        $gallery = Gallery::factory()->for($this->team)->create();

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.sign', $gallery),
            ['name' => 'clip.mp4', 'size' => 100],
        )->assertStatus(413)->assertJsonPath('code', 'storage_quota');
    });

    it('stores a video the browser uploaded straight to S3', function () {
        Event::fake(PhotoAdded::class);

        $gallery = Gallery::factory()->for($this->team)->create();
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 1000);
        $path = putDirectUpload('clip.mp4', $video);

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => $path],
        )->assertOk()->assertJsonStructure(['photo_id', 'status', 'remaining_storage_bytes']);

        $photo = $gallery->photos()->sole();

        expect($photo->name)->toBe('clip.mp4')
            ->and($photo->size)->toBe(strlen($video))
            ->and(Storage::disk('s3')->get($photo->path))->toBe($video)
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);

        Event::assertDispatched(PhotoAdded::class);
    });

    it('verifies the stored S3 object with one HEAD and skips deleting the moved temp key', function () {
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 100);

        $fake = fakeAwsS3Disk('tmp-for-tests', function ($command) use ($video) {
            return match ($command->getName()) {
                'HeadObject' => ['ContentLength' => strlen($video)],
                'GetObject' => ['Body' => Utils::streamFor($video)],
                'GetObjectAcl' => ['Grants' => [[
                    'Grantee' => [
                        'Type' => 'Group',
                        'URI' => 'http://acs.amazonaws.com/groups/global/AllUsers',
                    ],
                    'Permission' => 'READ',
                ]]],
                default => [],
            };
        });

        // Livewire fakes its temporary disk as `tmp-for-tests` during tests.
        // Point both disks at the same S3-backed adapter so the real
        // move-within-S3 path (and its final HEAD verification) is exercised.
        Storage::set('s3', Storage::disk('tmp-for-tests'));
        config(['filesystems.disks.tmp-for-tests.driver' => 's3']);

        $hashName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(new PendingDirectUpload('clip.mp4'));
        $tempKey = FileUploadConfiguration::path($hashName);
        $signedPath = TemporaryUploadedFile::signPath($hashName);

        $gallery = Gallery::factory()->for($this->team)->create();

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => $signedPath],
        )->assertOk();

        $photo = $gallery->photos()->sole();
        $commands = collect($fake->commands);

        // Move deletes the temp object once; the controller must not issue a
        // second DeleteObject for the already-moved key.
        expect($commands->where('name', 'DeleteObject')->where('input.Key', $tempKey))->toHaveCount(1)
            // verifyStoredPhoto must inspect the final object with a single HEAD.
            ->and($commands->where('name', 'HeadObject')->where('input.Key', $photo->path))->toHaveCount(1);
    });

    it('rejects a temporary object whose reported size does not match the stored bytes', function () {
        $gallery = Gallery::factory()->for($this->team)->create();
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 100);
        $hashName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(new PendingDirectUpload('clip.mp4'));

        FileUploadConfiguration::storage()->put(FileUploadConfiguration::path($hashName), $video);

        // A real subclass so `instanceof` and the inherited `disk` property
        // work, with a size that lies about the object the client actually PUT.
        // On S3 `getRealPath()` is the object key, so the fake exposes the key
        // instead of an absolute path, which also lets the local fake disk move
        // the object like the production bucket does.
        $fakeSize = strlen($video) + 10;
        $key = FileUploadConfiguration::path($hashName);

        // The photo disk must hold the object for the S3 move to run.
        Storage::disk('s3')->put($key, $video);

        $file = new class($hashName, 's3', $fakeSize, $key) extends TemporaryUploadedFile
        {
            public function __construct(string $path, string $disk, private int $fakeSize, private string $key)
            {
                parent::__construct($path, $disk);
            }

            public function getRealPath(): string
            {
                return $this->key;
            }

            public function getSize(): int
            {
                return $this->fakeSize;
            }

            public function getClientOriginalName(): string
            {
                return 'clip.mp4';
            }
        };

        expect(fn () => $gallery->addPhoto($file))
            ->toThrow(RuntimeException::class, 'The uploaded photo is incomplete in S3.');

        expect($gallery->photos()->count())->toBe(0);
    });

    it('treats a retried complete request for the same upload as idempotent', function () {
        Event::fake(PhotoAdded::class);

        $gallery = Gallery::factory()->for($this->team)->create();
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 1000);
        $uploadId = '11111111-2222-4333-8444-555555555555';
        $path = putDirectUpload('clip.mp4', $video);

        $first = $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => $path, 'upload_id' => $uploadId],
        )->assertOk();

        $photo = $gallery->photos()->sole();

        // Same signed path repeated (browser/proxy retry).
        $samePath = $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => $path, 'upload_id' => $uploadId],
        )->assertOk();

        // Manual Retry in the dock uploads new bytes to a fresh temp path but
        // keeps the entry's upload id.
        $retryPath = putDirectUpload('clip.mp4', $video);
        $newPath = $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => $retryPath, 'upload_id' => $uploadId],
        )->assertOk();

        expect($samePath->json('photo_id'))->toBe($first->json('photo_id'))
            ->and($newPath->json('photo_id'))->toBe($first->json('photo_id'))
            ->and($gallery->photos()->count())->toBe(1)
            ->and($photo->fresh()->version_count)->toBe(1)
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);

        Event::assertDispatchedTimes(PhotoAdded::class, 1);
    });

    it('creates a new version when the same name is uploaded with a new upload id', function () {
        Event::fake(PhotoAdded::class);

        $gallery = Gallery::factory()->for($this->team)->create();
        $video = "\x00\x00\x00\x18ftypmp42".str_repeat('video-bytes-', 100);
        $firstPath = putDirectUpload('clip.mp4', $video);

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => $firstPath, 'upload_id' => 'first-upload-id'],
        )->assertOk();

        $secondPath = putDirectUpload('clip.mp4', $video);

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => $secondPath, 'upload_id' => 'second-upload-id'],
        )->assertOk();

        expect($gallery->photos()->sole()->version_count)->toBe(2);
    });

    it('returns a validation error instead of a 500 when the temporary upload is gone', function () {
        $gallery = Gallery::factory()->for($this->team)->create();
        FileUploadConfiguration::storage();
        $hashName = TemporaryUploadedFile::generateHashNameWithOriginalNameEmbedded(new PendingDirectUpload('clip.mp4'));

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => TemporaryUploadedFile::signPath($hashName)],
        )->assertUnprocessable()
            ->assertJsonPath('code', 'temporary_missing');

        expect($gallery->photos()->count())->toBe(0);
    });

    it('turns a missing temporary S3 object size into an upload validation error', function () {
        $gallery = Gallery::factory()->for($this->team)->create();
        $file = new class('missing.jpg', 's3') extends TemporaryUploadedFile
        {
            public function getSize(): int
            {
                throw new RuntimeException('temporary object not found');
            }

            public function getClientOriginalName(): string
            {
                return 'missing.jpg';
            }
        };

        expect(fn () => app(GalleryUploadService::class)->store($gallery, $file))
            ->toThrow(GalleryUploadException::class);

        try {
            app(GalleryUploadService::class)->store($gallery, $file);
        } catch (GalleryUploadException $exception) {
            expect($exception->reason)->toBe(GalleryUploadException::TEMPORARY_MISSING);
        }
    });

    it('rejects a tampered temporary path', function () {
        $gallery = Gallery::factory()->for($this->team)->create();
        $path = putDirectUpload('clip.mp4', "\x00\x00\x00\x18ftypmp42");

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => 'deadbeef:'.explode(':', $path, 2)[1]],
        )->assertUnprocessable();

        expect($gallery->photos()->count())->toBe(0);
    });

    it('deletes the temporary object when the uploaded file is rejected', function () {
        $gallery = Gallery::factory()->for($this->team)->create();
        $path = putDirectUpload('clip.mp4', '<html>not a video</html>');

        $this->actingAs($this->user)->postJson(
            route('galleries.uploads.complete', $gallery),
            ['path' => $path],
        )->assertUnprocessable()->assertJsonPath('code', 'invalid_video');

        expect($gallery->photos()->count())->toBe(0)
            ->and(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path()))->toBe([]);
    });

    it('forbids signing or completing uploads to another team gallery', function () {
        $gallery = Gallery::factory()->for($this->team)->create();
        $path = putDirectUpload('clip.mp4', "\x00\x00\x00\x18ftypmp42");

        $this->actingAs(User::factory()->withPersonalTeam()->create());

        $this->postJson(route('galleries.uploads.sign', $gallery), ['name' => 'clip.mp4', 'size' => 100])
            ->assertForbidden();
        $this->postJson(route('galleries.uploads.complete', $gallery), ['path' => $path])
            ->assertForbidden();
    });
});

it('still throttles upload signing per user', function () {
    $gallery = Gallery::factory()->for($this->team)->create();

    // `throttle:300,1` hashes the authenticated user id into the limiter key.
    $key = sha1((string) $this->user->getAuthIdentifier());

    for ($hit = 0; $hit < 300; $hit++) {
        RateLimiter::hit($key, 60);
    }

    $this->actingAs($this->user)->postJson(
        route('galleries.uploads.sign', $gallery),
        ['name' => 'clip.mp4', 'size' => 100],
    )->assertStatus(429);
});
