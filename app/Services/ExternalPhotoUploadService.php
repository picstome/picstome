<?php

namespace App\Services;

use App\Events\PhotoAdded;
use App\Exceptions\GalleryUploadException;
use App\Exceptions\StorageQuotaExceededException;
use App\Models\Gallery;
use App\Models\Photo;
use App\Traits\Concerns\RespondsWithApiErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Throwable;

/**
 * Registers files received by the external API in a gallery.
 *
 * The multipart `POST /api/v1/photos` endpoint, the direct-to-S3 `sign`
 * endpoint and the upcoming `complete` endpoint share this service so naming,
 * versioning, hashing and the JSON envelope cannot drift between the entry
 * points.
 */
class ExternalPhotoUploadService
{
    use RespondsWithApiErrors;

    public function __construct(
        protected ExternalGalleryRevisionService $revisions,
    ) {}

    /**
     * Normalize the client filename while keeping the extension intact.
     */
    public function filename(string $requested, string $fallback = ''): string
    {
        $filename = Gallery::sanitizeFileName(basename($requested));

        if ($filename === '' || $filename === '.') {
            return Gallery::sanitizeFileName($fallback);
        }

        return $filename;
    }

    /**
     * Store the upload as a new photo or a new version of an existing one.
     *
     * `created` is false when the stored hash already matches the upload, so
     * the caller can answer 200 without dispatching `PhotoAdded` again.
     *
     * Callers must run `finalize()` when `created` is true, outside any
     * storage-error handling, so a failing hash write is not reported as a
     * storage failure.
     *
     * @return array{photo: Photo, created: bool}
     *
     * @throws Throwable when the storage layer fails
     */
    public function register(Gallery $gallery, UploadedFile $upload, string $filename, string $hash): array
    {
        $created = false;

        $photo = $gallery->withPhotoIdentityLock(Gallery::identityKey($filename), function () use ($gallery, $upload, $hash, $filename, &$created): Photo {
            $existing = $gallery->findLogicalPhotoBySourceName($filename);

            if ($existing) {
                if (is_string($existing->hash) && hash_equals($existing->hash, $hash)) {
                    return $existing;
                }

                $created = true;

                return $gallery->addVersion($upload, $existing);
            }

            $created = true;

            return $gallery->addPhoto($upload);
        });

        return ['photo' => $photo, 'created' => $created];
    }

    /**
     * Record the upload hash and dimensions and announce the new photo.
     *
     * Only for a photo created by `register()`; it raises events the caller
     * should not swallow as a storage failure.
     */
    public function finalize(Photo $photo, string $hash, ?int $width, ?int $height): void
    {
        $photo->forceFill([
            'hash' => $hash,
            'hash_algo' => 'sha256',
            'width' => $width,
            'height' => $height,
        ])->saveQuietly();

        PhotoAdded::dispatch($photo);
    }

    /**
     * Build the external API upload response.
     */
    public function response(Gallery $gallery, Photo $photo, string $hash, int $size, bool $created): JsonResponse
    {
        return response()->json([
            'id' => (string) $photo->id,
            'filename' => $photo->name,
            'rev' => $this->revisions->for($gallery->fresh()),
            'hash' => $hash,
            'size' => $size,
            'version_count' => $photo->version_count,
            'version_number' => $photo->currentVersionNumber(),
        ], $created ? 201 : 200);
    }

    /**
     * Translate a storage failure into the stable API error envelope.
     *
     * Anything that is not a known storage error is rethrown so the framework
     * can report it as a 500.
     *
     * @throws Throwable when the exception is not a storage failure
     */
    public function failure(Throwable $exception): JsonResponse
    {
        if ($exception instanceof StorageQuotaExceededException) {
            return $this->apiError('storage_quota_exceeded', __('There is not enough storage available.'), 413);
        }

        if ($exception instanceof RuntimeException
            && preg_match('/S3|storage/i', $exception->getMessage()) === 1) {
            report($exception);

            return $this->apiError(
                'storage_error',
                __('The photo could not be stored. Please try again.'),
                503,
            );
        }

        throw $exception;
    }

    /**
     * Translate a gallery upload rule rejection into the API error envelope.
     *
     * Quota failures reuse `storage_quota_exceeded`, the code the multipart
     * endpoint already returns, so a client handles both entry points alike.
     */
    public function rejection(GalleryUploadException $exception): JsonResponse
    {
        $status = match ($exception->reason) {
            GalleryUploadException::STORAGE_QUOTA,
            GalleryUploadException::FILE_TOO_LARGE => 413,
            default => 422,
        };

        $code = $exception->reason === GalleryUploadException::STORAGE_QUOTA
            ? 'storage_quota_exceeded'
            : $exception->reason;

        return $this->apiError($code, $exception->getMessage(), $status);
    }
}
