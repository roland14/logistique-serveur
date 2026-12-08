<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UtilisateurModificationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'nom_complet' => ['sometimes', 'required', 'string', 'min:2', 'max:150'],
            'email' => ['sometimes', 'nullable', 'email', 'max:160'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'fonction' => ['sometimes', 'nullable', 'string', 'max:120'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }
}
