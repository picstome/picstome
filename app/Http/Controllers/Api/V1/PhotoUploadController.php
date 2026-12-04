<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\MediaType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UploadPhotoRequest;
use App\Services\ExternalPhotoUploadService;
use App\Support\UploadContent;
use App\Traits\Concerns\FindsAuthorizedGallery;
use App\Traits\Concerns\RespondsWithApiErrors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Throwable;

class PhotoUploadController extends Controller
{
    use FindsAuthorizedGallery;
    use RespondsWithApiErrors;

    public function __invoke(
        UploadPhotoRequest $request,
        ExternalPhotoUploadService $uploads,
    ): JsonResponse {
        $gallery = $this->findAuthorizedGallery($request);

        if ($gallery instanceof JsonResponse) {
            return $gallery;
        }

        $file = $request->file('file');
        $filename = $uploads->filename((string) $request->string('filename'), $file->getClientOriginalName());

        $uploadedSize = (int) $file->getSize();

        if ($uploadedSize <= 0) {
            return $this->apiError('invalid_image', __('The uploaded file is empty.'), 422);
        }

        // Hash and dimensions are read from the temporary upload before the
        // file is moved to storage. If the client sent its own hash, verify it
        // here so a truncated or mutating upload is rejected before it creates
        // a photo/version that ProcessPhoto cannot read.
        $hash = hash_file('sha256', $file->getRealPath());
        $expectedHash = strtolower((string) $request->string('hash'));
        $expectedSize = (int) $request->integer('size');

        if ($expectedSize > 0 && $uploadedSize !== $expectedSize) {
            return $this->apiError(
                'upload_integrity_error',
                __('The uploaded file size does not match the client copy. Please try again.'),
                422,
            );
        }

        if ($expectedHash !== '' && ! hash_equals($expectedHash, $hash)) {
            return $this->apiError(
                'upload_integrity_error',
                __('The uploaded file changed during upload. Please try again.'),
                422,
            );
        }

        [$width, $height] = $this->dimensions($file);

        if ($this->isRasterImage($filename) && ($width === null || $height === null)) {
            return $this->apiError('invalid_image', __('The uploaded file is not a readable image.'), 422);
        }

        if (UploadContent::isVideo($filename) && ! UploadContent::isReadableVideo($file)) {
            return $this->apiError('invalid_video', __('The uploaded file is not a readable video.'), 422);
        }

        $upload = new UploadedFile(
            $file->getRealPath(),
            $filename,
            $file->getMimeType(),
            null,
            true,
        );

        try {
            ['photo' => $photo, 'created' => $created] = $uploads->register($gallery, $upload, $filename, $hash);
        } catch (Throwable $exception) {
            return $uploads->failure($exception);
        }

        if ($created) {
            $uploads->finalize($photo, $hash, $width, $height);
        }

        return $uploads->response($gallery, $photo, $hash, $uploadedSize, $created);
    }

    protected function isRasterImage(string $filename): bool
    {
        return in_array(
            strtolower(pathinfo($filename, PATHINFO_EXTENSION)),
            MediaType::UPLOAD_IMAGE_EXTENSIONS,
            true,
        );
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    protected function dimensions(UploadedFile $file): array
    {
        $size = @getimagesize($file->getRealPath());

        if (! is_array($size)) {
            return [null, null];
        }

        return [(int) $size[0], (int) $size[1]];
    }
}
