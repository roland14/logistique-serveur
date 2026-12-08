<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Attribuer un rôle : sur une liste de sites OU sur tous les sites ; date de fin = intérim. */
class AffectationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'role_id' => ['required', 'uuid'],
            'tous_sites' => ['sometimes', 'boolean'],
            'site_ids' => ['sometimes', 'array', 'prohibited_if:tous_sites,true'],
            'site_ids.*' => ['uuid', 'distinct'],
            'date_debut' => ['nullable', 'date_format:Y-m-d'],
            'date_fin' => ['nullable', 'date_format:Y-m-d'],
            'motif' => ['nullable', 'string', 'max:250'],
        ];
    }

    public function messages(): array
    {
        return ['site_ids.prohibited_if' => 'Choisissez « tous les sites » OU une liste de sites, pas les deux.'];
    }

    public function after(): array
    {
        return [function ($validator) {
            $debut = $this->input('date_debut') ?? today()->toDateString();
            if ($this->filled('date_fin') && $this->input('date_fin') < $debut) {
                $validator->errors()->add('date_fin', 'La date de fin est antérieure à la date de début.');
            }
        }];
    }
}
