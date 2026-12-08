<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AffectationModificationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'tous_sites' => ['sometimes', 'boolean'],
            'site_ids' => ['sometimes', 'nullable', 'array', 'prohibited_if:tous_sites,true'],
            'site_ids.*' => ['uuid', 'distinct'],
            'date_fin' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'motif' => ['sometimes', 'nullable', 'string', 'max:250'],
        ];
    }

    public function messages(): array
    {
        return ['site_ids.prohibited_if' => 'Choisissez « tous les sites » OU une liste de sites, pas les deux.'];
    }
}
