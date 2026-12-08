<?php

namespace App\Modules\Achats\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Réception d'une livraison fournisseur sur un bon de commande. */
class ReceptionCommandeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'numero_bl' => ['required', 'string', 'max:60'],
            'date_reception' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lignes' => ['required', 'array', 'min:1', 'max:300'],
            'lignes.*.ligne_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.emplacement_id' => ['sometimes', 'nullable', 'uuid'],
            'lignes.*.lot' => ['sometimes', 'nullable', 'string', 'max:60'],
            'lignes.*.date_peremption' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lignes.*.series' => ['sometimes', 'array', 'max:1000'],
            'lignes.*.series.*' => ['string', 'max:80'],
        ];
    }
}
