<?php

namespace App\Modules\Stock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Création (POST) ou modification (PATCH) d'un emplacement. Le code ne se modifie pas. */
class EmplacementRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');

        return [
            'code' => $creation ? ['required', 'string', 'max:30'] : ['prohibited'],
            'libelle' => ['sometimes', 'nullable', 'string', 'max:120'],
            'type_emplacement' => ['sometimes', 'in:STOCKAGE,QUARANTAINE,RECEPTION,EXPEDITION'],
            'ordre_prelevement' => ['sometimes', 'integer', 'min:0', 'max:99999'],
            'actif' => $creation ? ['prohibited'] : ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['code.prohibited' => "Le code d'un emplacement ne se modifie pas (il figure sur les bons déjà émis)."];
    }
}
