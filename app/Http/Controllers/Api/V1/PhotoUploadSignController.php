<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\GalleryUploadException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SignPhotoUploadRequest;
use App\Services\ExternalPhotoUploadService;
use App\Services\GalleryUploadService;
use App\Support\PendingDirectUpload;
use App\Traits\Concerns\FindsAuthorizedGallery;
use App\Traits\Concerns\RespondsWithApiErrors;
use Illuminate\Http\JsonResponse;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;

/**
 * Pre-signed S3 PUT URL for one external API upload.
 *
 * Uploads go `sign` → PUT straight to the bucket → `complete`, exactly like
 * the web uploader. The bytes never pass through PHP, so `post_max_size` and
 * the proxy timeout do not limit file size. When uploads are not on S3 the
 * endpoint answers `direct: false` so the client falls back to the multipart
 * `POST /api/v1/photos`.
 */
class PhotoUploadSignController extends Controller
{
    use FindsAuthorizedGallery;
    use RespondsWithApiErrors;

    public function __invoke(
        SignPhotoUploadRequest $request,
        ExternalPhotoUploadService $uploads,
        GalleryUploadService $galleryUploads,
        GenerateSignedUploadUrl $signer,
    ): JsonResponse {
        $gallery = $this->findAuthorizedGallery($request);

        if ($gallery instanceof JsonResponse) {
            return $gallery;
        }

        $filename = $uploads->filename((string) $request->string('filename'));
        $hash = strtolower((string) $request->string('hash'));
        $size = (int) $request->integer('size');

        // The same name with the same hash is already stored: no bytes need to
        // move, so answer like the multipart endpoint would.
        $existing = $gallery->findLogicalPhotoBySourceName($filename);

        if ($existing && is_string($existing->hash) && hash_equals($existing->hash, $hash)) {
            $response = $uploads->response($gallery, $existing, $hash, $size, false);

            return $response->setData(['unchanged' => true] + $response->getData(true));
        }

        if (! FileUploadConfiguration::isUsingS3()) {
            return response()->json(['unchanged' => false, 'direct' => false]);
        }

        try {
            $galleryUploads->assertCanUpload($gallery, $filename, $size, GalleryUploadService::ACTION_VERSION);
        } catch (GalleryUploadException $exception) {
            return $uploads->rejection($exception);
        }

        $signed = $signer->forS3(new PendingDirectUpload($filename));

        return response()->json([
            'unchanged' => false,
            'direct' => true,
            'method' => 'PUT',
            'url' => $signed['url'],
            'headers' => (object) PendingDirectUpload::clientHeaders($signed['headers']),
            'path' => $signed['path'],
            'expires_in' => FileUploadConfiguration::maxUploadTime() * 60,
        ]);
    }
}
