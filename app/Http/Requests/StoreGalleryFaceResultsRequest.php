<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates a batch of browser-computed face results. The embeddings are
 * checked for exact size and finite values in the service, then stored as
 * packed float32 bytes.
 */
class StoreGalleryFaceResultsRequest extends FormRequest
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
            'token' => ['required', 'uuid'],
            'model_version' => ['required', 'string', Rule::in([(string) config('faces.model_version')])],
            'results' => ['required', 'array', 'min:1', 'max:50'],
            'results.*.photo_id' => ['required', 'integer', 'distinct'],
            'results.*.version_key' => ['required', 'string', 'max:120'],
            'results.*.error' => ['nullable', 'string', 'max:255'],
            'results.*.faces' => ['nullable', 'array', 'max:'.(int) config('faces.max_faces_per_photo', 80)],
            'results.*.faces.*.x' => ['required', 'numeric', 'min:0', 'max:1'],
            'results.*.faces.*.y' => ['required', 'numeric', 'min:0', 'max:1'],
            'results.*.faces.*.width' => ['required', 'numeric', 'gt:0', 'max:1'],
            'results.*.faces.*.height' => ['required', 'numeric', 'gt:0', 'max:1'],
            'results.*.faces.*.score' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'results.*.faces.*.quality' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'results.*.faces.*.embedding' => ['required', 'string', 'max:4096'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach ((array) $this->input('results', []) as $index => $result) {
                    foreach ((array) ($result['faces'] ?? []) as $faceIndex => $face) {
                        if (! is_array($face)) {
                            continue;
                        }

                        $x = (float) ($face['x'] ?? 0);
                        $y = (float) ($face['y'] ?? 0);
                        $width = (float) ($face['width'] ?? 0);
                        $height = (float) ($face['height'] ?? 0);

                        if ($x + $width > 1.05 || $y + $height > 1.05) {
                            $validator->errors()->add(
                                "results.{$index}.faces.{$faceIndex}.width",
                                __('The face box is outside the photo.'),
                            );
                        }
                    }
                }
            },
        ];
    }
}
