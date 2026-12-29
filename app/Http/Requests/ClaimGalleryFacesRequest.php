<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Requests the next batch of photos for the photographer's browser scan.
 */
class ClaimGalleryFacesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('gallery')) ?? false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ];
    }
}
