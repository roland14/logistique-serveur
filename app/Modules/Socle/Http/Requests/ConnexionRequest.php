<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConnexionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'identifiant' => ['required', 'string', 'max:160'],
            'mot_de_passe' => ['required', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'identifiant.required' => "Indiquez votre identifiant ou votre adresse e-mail.",
            'mot_de_passe.required' => 'Indiquez votre mot de passe.',
        ];
    }
}
