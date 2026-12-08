<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RoleModificationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'nom' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'max:80'],
        ];
    }
}
