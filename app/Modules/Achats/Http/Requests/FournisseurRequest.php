<?php

namespace App\Modules\Achats\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Création (POST) ou modification (PATCH) d'un fournisseur. Le code ne se modifie pas. */
class FournisseurRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');

        return [
            'code' => $creation ? ['nullable', 'string', 'max:20'] : ['prohibited'],          // vide : proposé (Huawei Technologies -> HT01)
            'nom' => [$creation ? 'required' : 'sometimes', 'string', 'min:2', 'max:150'],
            'nif' => ['sometimes', 'nullable', 'string', 'max:40'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'adresse' => ['sometimes', 'nullable', 'string', 'max:250'],
            'contact' => ['sometimes', 'nullable', 'string', 'max:150'],
            'delai_jours' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'actif' => $creation ? ['prohibited'] : ['sometimes', 'boolean'],
        ];
    }
}
