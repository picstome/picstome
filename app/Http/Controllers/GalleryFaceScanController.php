<?php

namespace App\Http\Controllers;

use App\Http\Requests\ClaimGalleryFacesRequest;
use App\Http\Requests\StoreGalleryFaceClustersRequest;
use App\Http\Requests\StoreGalleryFaceResultsRequest;
use App\Models\Gallery;
use App\Models\Photo;
use App\Services\GalleryFaceScanService;
use App\Services\GalleryPeopleService;
use Illuminate\Http\JsonResponse;

/**
 * JSON endpoints consumed by the persistent browser face scanner.
 *
 * All computer vision runs in the photographer's browser. This controller
 * only leases batches, persists validated embeddings and stores the proposed
 * clusters so results survive navigation and reloads.
 */
class GalleryFaceScanController extends Controller
{
    public function state(Gallery $gallery, GalleryFaceScanService $faces): JsonResponse
    {
        return response()->json([
            'state' => $faces->state($gallery),
        ]);
    }

    public function photoFaces(
        Gallery $gallery,
        Photo $photo,
        GalleryFaceScanService $faces,
    ): JsonResponse {
        abort_unless((int) $photo->gallery_id === (int) $gallery->id, 404);

        return response()->json([
            'faces' => $faces->storedFacesForPhoto($photo),
        ]);
    }

    public function claim(
        ClaimGalleryFacesRequest $request,
        Gallery $gallery,
        GalleryFaceScanService $faces,
    ): JsonResponse {
        return response()->json($faces->claim(
            $gallery,
            (string) $request->input('token'),
            $request->filled('limit') ? (int) $request->input('limit') : null,
        ));
    }

    public function results(
        StoreGalleryFaceResultsRequest $request,
        Gallery $gallery,
        GalleryFaceScanService $faces,
    ): JsonResponse {
        $state = $faces->storeResults(
            $gallery,
            (string) $request->input('token'),
            $request->input('results', []),
        );

        return response()->json(['state' => $state]);
    }

    public function retryFailed(
        ClaimGalleryFacesRequest $request,
        Gallery $gallery,
        GalleryFaceScanService $faces,
    ): JsonResponse {
        return response()->json([
            'state' => $faces->retryFailed($gallery),
        ]);
    }

    public function clusterData(Gallery $gallery, GalleryFaceScanService $faces): JsonResponse
    {
        return response()->json($faces->clusterData($gallery));
    }

    public function clusters(
        StoreGalleryFaceClustersRequest $request,
        Gallery $gallery,
        GalleryFaceScanService $faces,
        GalleryPeopleService $people,
    ): JsonResponse {
        $result = $people->applyClusters(
            $gallery,
            $request->input('clusters', []),
            $request->input('ignored_face_ids', []),
        );

        return response()->json([
            ...$result,
            'state' => $faces->state($gallery),
        ]);
    }
}
