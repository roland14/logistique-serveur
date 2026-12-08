<?php

namespace App\Modules\Demandes\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Service d'une demande : quantités à sortir maintenant, ligne par ligne (emplacement, lot, numéros de série si besoin). */
class ServiceRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lignes' => ['required', 'array', 'min:1', 'max:200'],
            'lignes.*.ligne_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.emplacement_id' => ['sometimes', 'nullable', 'uuid'],
            'lignes.*.lot' => ['sometimes', 'nullable', 'string', 'max:60'],
            'lignes.*.series' => ['sometimes', 'array', 'max:1000'],
            'lignes.*.series.*' => ['string', 'max:80'],
        ];
    }
}
