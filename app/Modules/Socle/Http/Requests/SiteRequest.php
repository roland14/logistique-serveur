<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SiteRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');
        $requis = $creation ? 'required' : 'sometimes';

        return [
            'code' => $creation ? ['required', 'string', 'max:20'] : ['prohibited'],
            'nom' => [$requis, 'string', 'max:120'],
            'type_site' => ['sometimes', 'in:MAGASIN,ENTREPOT,DEPOT'],
            'localite' => ['sometimes', 'nullable', 'string', 'max:80'],
            'adresse' => ['sometimes', 'nullable', 'string', 'max:250'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['code.prohibited' => "Le code d'un site ne se modifie pas (il figure sur les bons déjà émis)."];
    }
}
