<?php

namespace App\Http\Controllers;

use App\Http\Requests\GalleryDownloadRequest;
use App\Models\Gallery;
use App\Models\GalleryArchive;
use App\Services\GalleryArchiveService;
use App\Services\GalleryPhotoQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Owner-facing full-gallery download.
 *
 * The request returns a presigned S3 URL once the ZIP is ready, or redirects
 * to the gallery Download tab while it is built.
 */
class GalleryDownloadController extends Controller
{
    public function __invoke(
        GalleryDownloadRequest $request,
        Gallery $gallery,
        GalleryArchiveService $service,
    ): RedirectResponse {
        $selection = $request->selectionFor($gallery);
        $archive = $service->findOrCreate($gallery, $selection, Auth::user());

        if ($archive->isReady()) {
            $archive->recordDownload();

            return redirect()->away($service->temporaryUrl($archive));
        }

        return redirect()->route('galleries.show', [
            'gallery' => $gallery,
            'activeTab' => 'download',
        ] + GalleryPhotoQuery::fromArray($selection)->toQuery());
    }

    public function archive(
        Gallery $gallery,
        GalleryArchive $archive,
        GalleryArchiveService $service,
    ): RedirectResponse {
        abort_unless($archive->gallery_id === $gallery->id, 404);

        if (! $archive->isReady()) {
            return redirect()->route('galleries.show', [
                'gallery' => $gallery,
                'activeTab' => 'download',
            ]);
        }

        $archive->recordDownload();

        return redirect()->away($service->temporaryUrl($archive));
    }
}
