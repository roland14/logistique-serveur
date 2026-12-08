<?php

namespace App\Modules\Stock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Réception d'un transfert. Sans lignes : tout est reçu, à l'emplacement GENERAL. */
class ReceptionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'date_reception' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lignes' => ['sometimes', 'array', 'max:500'],
            'lignes.*.ligne_id' => ['required', 'uuid', 'distinct'],
            'lignes.*.quantite_recue' => ['required', 'numeric', 'min:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.motif_ecart' => ['sometimes', 'nullable', 'string', 'max:250'],
            'lignes.*.emplacement_id' => ['sometimes', 'nullable', 'uuid'],
            'lignes.*.series_manquantes' => ['sometimes', 'array', 'max:1000'],
            'lignes.*.series_manquantes.*' => ['string', 'max:80'],
        ];
    }
}
