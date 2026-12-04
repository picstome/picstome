<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\ApiFormRequest;

class SignPhotoUploadRequest extends ApiFormRequest
{
    /**
     * Size and hash are required: they let `sign` answer "unchanged" without
     * signing and reject a file that cannot be stored before any bytes move.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'gallery_id' => ['required', 'string', 'ulid'],
            'filename' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1'],
            'hash' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
        ];
    }
}
