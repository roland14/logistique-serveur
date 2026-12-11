<?php

namespace App\Modules\Stock\Http\Requests;

use App\Modules\Catalogue\Http\Requests\SaisieParConditionnement;
use Illuminate\Foundation\Http\FormRequest;

/** Expédition d'un transfert vers un autre site. */
class ExpeditionRequest extends FormRequest
{
    use SaisieParConditionnement;

    public function rules(): array
    {
        return [
            'site_depart_id' => ['required', 'uuid'],
            'site_arrivee_id' => ['required', 'uuid'],
            'date_expedition' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'transporteur' => ['sometimes', 'nullable', 'string', 'max:150'],
            'vehicule' => ['sometimes', 'nullable', 'string', 'max:60'],
            'chauffeur' => ['sometimes', 'nullable', 'string', 'max:150'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'ignorer_reservations' => ['sometimes', 'boolean'],
            'lignes' => ['required', 'array', 'min:1', 'max:500'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.lot' => ['sometimes', 'nullable', 'string', 'max:60'],
            'lignes.*.date_peremption' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lignes.*.series' => ['sometimes', 'array', 'max:1000'],
            'lignes.*.series.*' => ['string', 'max:80'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.emplacement_id' => ['sometimes', 'nullable', 'uuid'],
            ...self::reglesConditionnement(),
        ];
    }
}
