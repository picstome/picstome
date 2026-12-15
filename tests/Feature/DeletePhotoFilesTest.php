<?php

use App\Jobs\DeletePhotoFiles;
use App\Models\Gallery;
use App\Models\Photo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('deletes S3 files in batches of up to 1000 keys', function () {
    $fake = fakeAwsS3Disk('s3', fn () => ['Errors' => []], root: 'photos-root');

    $paths = collect(range(0, 1000))
        ->map(fn (int $index): string => "galleries/photos/photo-{$index}.jpg")
        ->all();

    (new DeletePhotoFiles($paths, 's3'))->handle();

    $commands = collect($fake->commands);

    expect($commands->pluck('name')->unique()->values()->all())->toBe(['DeleteObjects'])
        ->and($commands)->toHaveCount(2)
        ->and($commands[0]['input']['Bucket'])->toBe('test-bucket')
        ->and($commands[0]['input']['Delete']['Objects'])->toHaveCount(1000)
        ->and($commands[1]['input']['Delete']['Objects'])->toHaveCount(1)
        ->and($commands[0]['input']['Delete']['Objects'][0]['Key'])
        ->toBe('photos-root/galleries/photos/photo-0.jpg')
        ->and($commands[1]['input']['Delete']['Objects'][0]['Key'])
        ->toBe('photos-root/galleries/photos/photo-1000.jpg');
});

it('keeps paths still referenced by a photo or version out of the S3 batch', function () {
    $fake = fakeAwsS3Disk('s3', fn () => ['Errors' => []]);

    $gallery = Gallery::factory()->create();
    Photo::factory()->for($gallery)->create([
        'path' => 'galleries/keep.jpg',
        'disk' => 's3',
    ]);

    (new DeletePhotoFiles([
        'galleries/keep.jpg',
        'galleries/orphan.jpg',
        'galleries/orphan.jpg',
    ], 's3'))->handle();

    $objects = collect($fake->commands)
        ->where('name', 'DeleteObjects')
        ->flatMap(fn (array $command) => $command['input']['Delete']['Objects'])
        ->pluck('Key')
        ->all();

    expect($objects)->toBe(['galleries/orphan.jpg']);
});

it('logs and retries when S3 reports partial delete errors', function () {
    Log::spy();

    $fake = fakeAwsS3Disk('s3', fn () => [
        'Errors' => [
            [
                'Key' => 'galleries/locked.jpg',
                'Code' => 'AccessDenied',
                'Message' => 'Access denied',
            ],
        ],
    ]);

    $paths = collect(range(0, 1000))
        ->map(fn (int $index): string => "galleries/photo-{$index}.jpg")
        ->all();

    expect(fn () => (new DeletePhotoFiles($paths, 's3'))->handle())
        ->toThrow(RuntimeException::class, 'Could not delete 2 photo file(s) from S3.');

    // Both chunks were attempted before raising for the queue retry.
    expect(collect($fake->commands)->where('name', 'DeleteObjects'))->toHaveCount(2);

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(fn (string $message, array $context) => $message === 'Some photo files could not be deleted from S3.'
            && ($context['errors'][0]['Key'] ?? null) === 'galleries/locked.jpg');
});

it('falls back to the disk delete for non-S3 disks', function () {
    Storage::fake('public');
    Storage::disk('public')->put('galleries/orphan.jpg', 'orphan');
    Storage::disk('public')->put('galleries/kept.jpg', 'kept');

    $gallery = Gallery::factory()->create();
    Photo::factory()->for($gallery)->create([
        'path' => 'galleries/kept.jpg',
        'disk' => 'public',
    ]);

    (new DeletePhotoFiles([
        'galleries/orphan.jpg',
        'galleries/kept.jpg',
        'galleries/missing.jpg',
    ], 'public'))->handle();

    Storage::disk('public')->assertMissing('galleries/orphan.jpg')
        ->assertMissing('galleries/missing.jpg')
        ->assertExists('galleries/kept.jpg');
});
