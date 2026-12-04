<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\ApiFormRequest;

class CompletePhotoUploadRequest extends ApiFormRequest
{
    /**
     * `path` is the HMAC-signed temporary key handed out by `sign`, `size` and
     * `hash` are the client copy used to check the object before registering it.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'gallery_id' => ['required', 'string', 'ulid'],
            'path' => ['required', 'string', 'max:2048'],
            'size' => ['required', 'integer', 'min:1'],
            'hash' => ['required', 'string', 'regex:/^[a-fA-F0-9]{64}$/'],
        ];
    }
}
