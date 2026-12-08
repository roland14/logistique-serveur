<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RenouvellementRequest extends FormRequest
{
    public function rules(): array
    {
        return ['jeton_renouvellement' => ['required', 'string', 'min:20', 'max:200']];
    }

    public function messages(): array
    {
        return ['jeton_renouvellement.required' => 'Le jeton de renouvellement est obligatoire.'];
    }
}
