<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\GalleryUploadException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CompletePhotoUploadRequest;
use App\Models\Gallery;
use App\Services\ExternalPhotoUploadService;
use App\Services\GalleryUploadService;
use App\Support\UploadContent;
use App\Traits\Concerns\FindsAuthorizedGallery;
use App\Traits\Concerns\RespondsWithApiErrors;
use Illuminate\Http\JsonResponse;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * Registers a file the external API client already PUT straight to S3.
 *
 * Flow: `POST /api/v1/photos/sign` → the client PUTs the bytes to the bucket
 * with the pre-signed URL → `POST /api/v1/photos/complete` (this endpoint)
 * moves the temporary object into the gallery, exactly like the web uploader.
 * The bytes never pass through PHP, so `post_max_size` and the proxy timeout
 * do not limit file size.
 *
 * The client-provided sha256 is stored, not recomputed: files can be tens of
 * GB, and reading them back from S3 inside the request is not viable. The
 * server instead verifies the real object size against the client's `size` and
 * trusts the `hash` (used by Sync for de-duplication). Content checks only
 * read the header bytes with a ranged GET.
 */
class PhotoUploadCompleteController extends Controller
{
    use FindsAuthorizedGallery;
    use RespondsWithApiErrors;

    public function __invoke(
        CompletePhotoUploadRequest $request,
        ExternalPhotoUploadService $uploads,
        GalleryUploadService $galleryUploads,
    ): JsonResponse {
        set_time_limit(300);

        $gallery = $this->findAuthorizedGallery($request);

        if ($gallery instanceof JsonResponse) {
            return $gallery;
        }

        // Only paths signed by `sign()` (HMAC with the app key) are accepted,
        // so a client cannot register somebody else's temporary object.
        $key = TemporaryUploadedFile::extractPathFromSignedPath((string) $request->input('path'));

        if ($key === false || ! FileUploadConfiguration::isUsingS3()) {
            return $this->apiError('invalid_upload', __('The file could not be uploaded. Please try again.'), 422);
        }

        $file = TemporaryUploadedFile::createFromLivewire($key);

        if (! $file->exists()) {
            return $this->apiError('upload_missing', __('The file could not be uploaded. Please try again.'), 422);
        }

        $stored = false;

        try {
            // The original name was embedded in the signed key by `sign()`.
            $filename = $uploads->filename($file->getClientOriginalName());
            $hash = strtolower((string) $request->string('hash'));
            $size = (int) $file->getSize();

            if ($size !== (int) $request->integer('size')) {
                return $this->apiError(
                    'upload_integrity_error',
                    __('The uploaded file size does not match the client copy. Please try again.'),
                    422,
                );
            }

            // Re-check with the real size: the PUT does not limit the
            // Content-Length and the quota may have changed since `sign()`.
            try {
                $galleryUploads->assertCanUpload($gallery, $filename, $size, GalleryUploadService::ACTION_VERSION);
            } catch (GalleryUploadException $exception) {
                return $uploads->rejection($exception);
            }

            if (UploadContent::isVideo($filename) && ! UploadContent::isReadableVideo($file)) {
                return $this->apiError('invalid_video', __('The uploaded file is not a readable video.'), 422);
            }

            if (UploadContent::isImage($filename) && ! UploadContent::isReadableImage($file)) {
                return $this->apiError('invalid_image', __('The uploaded file is not a readable image.'), 422);
            }

            try {
                ['photo' => $photo, 'created' => $created] = $uploads->register($gallery, $file, $filename, $hash);
                $stored = $created;
            } catch (Throwable $exception) {
                return $uploads->failure($exception);
            }
        } finally {
            // A newly registered S3 upload was already moved out of the
            // temporary area; a rejected, duplicate or failed one still needs
            // cleanup so it does not wait for the tmp sweep.
            if (! $stored || ! Gallery::temporaryUploadMovesWithinS3($file)) {
                $file->delete();
            }
        }

        // Dimensions are filled in later by ProcessPhoto.
        if ($created) {
            $uploads->finalize($photo, $hash, null, null);
        }

        return $uploads->response($gallery, $photo, $hash, $size, $created);
    }
}
