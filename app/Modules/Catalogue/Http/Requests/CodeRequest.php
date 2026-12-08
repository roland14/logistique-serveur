<?php

namespace App\Modules\Catalogue\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CodeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:60'],
            'origine' => ['sometimes', 'in:ANCIEN,FOURNISSEUR,CODE_BARRES,AUTRE'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }
}
