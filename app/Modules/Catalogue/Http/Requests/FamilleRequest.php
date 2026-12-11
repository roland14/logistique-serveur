<?php

namespace App\Modules\Catalogue\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class FamilleRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');

        return [
            'code' => ['nullable', 'string', 'max:20'],      // vide à la création : proposé (I01, II01…) ; modifiable ensuite
            'prefixe' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,3}$/'],     // lettres des références d'articles
            'nom' => [$creation ? 'required' : 'sometimes', 'string', 'max:120'],
            'parent_id' => ['sometimes', 'nullable', 'uuid'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }
}
