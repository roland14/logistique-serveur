<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ChangementMotDePasseRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'ancien_mot_de_passe' => ['required', 'string', 'max:200'],
            'nouveau_mot_de_passe' => ['required', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'ancien_mot_de_passe.required' => "Indiquez l'ancien mot de passe.",
            'nouveau_mot_de_passe.required' => 'Indiquez le nouveau mot de passe.',
        ];
    }
}
