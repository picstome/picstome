<?php

namespace App\Http\Controllers;

use App\Models\Photo;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a thumbnail from the team's own galleries to the Year in Review page.
 *
 * The story is drawn on a canvas to export the PNG and the video, so the
 * photos must be same-origin: loading the CDN URL directly would taint the
 * canvas and make `toBlob()` / `captureStream()` fail. Only small thumbnails
 * are served, only to the team that owns them, and only for ready images.
 */
class YearInReviewPhotoController extends Controller
{
    public function __invoke(Photo $photo): StreamedResponse
    {
        Gate::authorize('view', $photo);

        abort_unless($photo->isImage(), 404);
        abort_unless(in_array($photo->status, Photo::READY_STATUSES, true), 404);

        $disk = Storage::disk($photo->diskOrDefault());
        $path = $photo->thumb_path ?: $photo->path;

        if (! $disk->exists($path) && $photo->thumb_path && $disk->exists($photo->path)) {
            $path = $photo->path;
        }

        abort_unless($disk->exists($path), 404);

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        abort_unless(in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'tiff', 'tif'], true), 404);

        return $disk->response($path, null, [
            'Content-Type' => $disk->mimeType($path) ?: 'image/'.$extension,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
