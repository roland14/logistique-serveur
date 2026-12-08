<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DirectionRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');

        return [
            'code' => $creation ? ['required', 'string', 'max:20'] : ['prohibited'],
            'nom' => [$creation ? 'required' : 'sometimes', 'string', 'max:150'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }
}
