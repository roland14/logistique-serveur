<?php

namespace App\Modules\Catalogue\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UniteRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');

        return [
            'code' => $creation ? ['required', 'string', 'max:12'] : ['prohibited'],
            'nom' => [$creation ? 'required' : 'sometimes', 'string', 'max:60'],
            'decimales' => ['sometimes', 'integer', 'min:0', 'max:3'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }
}
