<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UtilisateurRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'identifiant' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/'],
            'nom_complet' => ['required', 'string', 'min:2', 'max:150'],
            'email' => ['nullable', 'email', 'max:160'],
            'telephone' => ['nullable', 'string', 'max:40'],
            'fonction' => ['nullable', 'string', 'max:120'],
            'mot_de_passe_provisoire' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return ['identifiant.regex' => "L'identifiant ne peut contenir que des lettres sans accent, des chiffres, et les signes . _ -"];
    }
}
