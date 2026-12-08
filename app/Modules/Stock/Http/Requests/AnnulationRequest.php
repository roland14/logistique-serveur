<?php

namespace App\Modules\Stock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AnnulationRequest extends FormRequest
{
    public function rules(): array
    {
        return ['motif' => ['required', 'string', 'min:5', 'max:250']];
    }
}
