<?php

namespace App\Modules\Stock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Ouverture d'un inventaire. */
class InventaireRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'site_id' => ['required', 'uuid'],
            'type_inventaire' => ['required', 'in:COMPLET,PARTIEL,TOURNANT'],
            'libelle' => ['sometimes', 'nullable', 'string', 'max:150'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'emplacement_ids' => ['sometimes', 'array', 'max:500'],
            'emplacement_ids.*' => ['uuid'],
            'article_ids' => ['sometimes', 'array', 'max:2000'],
            'article_ids.*' => ['uuid'],
            'famille_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }
}
