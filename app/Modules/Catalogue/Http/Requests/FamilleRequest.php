<?php

namespace App\Modules\Catalogue\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class FamilleRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');

        return [
            'code' => $creation ? ['required', 'string', 'max:20'] : ['prohibited'],
            'nom' => [$creation ? 'required' : 'sometimes', 'string', 'max:120'],
            'parent_id' => ['sometimes', 'nullable', 'uuid'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }
}
