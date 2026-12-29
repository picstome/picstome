<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Accepts the browser clusterer's grouping proposal for currently unassigned
 * faces. Existing assignments are never overwritten.
 */
class StoreGalleryFaceClustersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('gallery')) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'model_version' => ['required', 'string', 'in:'.config('faces.model_version')],
            'clusters' => ['present', 'array', 'max:10000'],
            'clusters.*.person_id' => ['nullable', 'integer', 'min:1'],
            'clusters.*.face_ids' => ['required', 'array', 'min:1', 'max:5000'],
            'clusters.*.face_ids.*' => ['required', 'integer', 'min:1'],
            'ignored_face_ids' => ['sometimes', 'array', 'max:5000'],
            'ignored_face_ids.*' => ['required', 'integer', 'min:1'],
        ];
    }
}
