<?php

namespace App\Http\Requests;

use App\Models\Gallery;
use App\Services\GalleryArchiveService;
use App\Services\GalleryPeopleService;
use App\Services\GalleryPhotoQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * Validates the filters accepted by owner and shared bulk-download routes.
 *
 * The criteria mirror GalleryPhotoQuery, so a direct download URL can never
 * select a wider set than the grid filter it represents.
 */
class GalleryDownloadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'favorites' => ['sometimes', 'in:true,false,1,0'],
            'rating' => ['sometimes', 'nullable', 'integer', 'between:1,5'],
            'comments' => ['sometimes', 'in:true,false,1,0'],
            'people' => ['sometimes', 'array', 'max:50'],
            'people.*' => ['integer', 'distinct', 'min:1'],
        ];
    }

    /**
     * Canonical selection criteria for GalleryArchiveService. Shared requests
     * strip rating and disabled share filters after the people ownership
     * check, so controllers validate once per request.
     *
     * @return array<string, mixed>
     */
    public function selectionFor(Gallery $gallery, bool $allowRating = true, bool $forShared = false): array
    {
        $criteria = array_filter([
            'favorites' => $this->boolean('favorites') ? true : null,
            'rating' => $allowRating && $this->filled('rating') ? (int) $this->input('rating') : null,
            'comments' => $this->boolean('comments') ? true : null,
            'people' => $this->input('people') ?: null,
        ], fn ($value) => $value !== null);

        if (isset($criteria['people'])) {
            if (! $gallery->ownerCanSeePeopleFeature()) {
                throw ValidationException::withMessages([
                    'people' => __('People are not available for this gallery.'),
                ]);
            }

            $ids = array_values(array_unique(array_map('intval', (array) $criteria['people'])));
            sort($ids);

            $valid = app(GalleryPeopleService::class)->validPersonIds($gallery, $ids);

            if ($valid !== $ids) {
                throw ValidationException::withMessages([
                    'people' => __('The selected people do not belong to this gallery.'),
                ]);
            }

            $criteria['people'] = $valid;
        }

        $criteria = GalleryPhotoQuery::fromArray($criteria)->downloadCriteria();

        if ($forShared) {
            $criteria = app(GalleryArchiveService::class)->restrictSharedSelection($gallery, $criteria);
        }

        return $criteria;
    }
}
