<?php

namespace App\Modules\Stock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ClotureRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'date_cloture' => ['required', 'date_format:Y-m-d'],
            'motif' => ['sometimes', 'nullable', 'string', 'max:250'],
            'forcer' => ['sometimes', 'boolean'],
        ];
    }
}
