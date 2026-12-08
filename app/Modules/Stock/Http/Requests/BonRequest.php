<?php

namespace App\Modules\Stock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Champs communs aux bons d'entrée et de sortie. */
abstract class BonRequest extends FormRequest
{
    /** @return array<string, array<int, string>> */
    protected function communes(): array
    {
        return [
            'site_id' => ['required', 'uuid'],
            'date_piece' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'direction_id' => ['sometimes', 'nullable', 'uuid'],
            'demandeur' => ['sometimes', 'nullable', 'string', 'max:150'],
            'projet' => ['sometimes', 'nullable', 'string', 'max:120'],
            'fournisseur' => ['sometimes', 'nullable', 'string', 'max:150'],
            'reference_externe' => ['sometimes', 'nullable', 'string', 'max:80'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'confirmer_doublon' => ['sometimes', 'boolean'],
            'lignes' => ['required', 'array', 'min:1', 'max:500'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.lot' => ['sometimes', 'nullable', 'string', 'max:60'],
            'lignes.*.date_peremption' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lignes.*.series' => ['sometimes', 'array', 'max:1000'],
            'lignes.*.series.*' => ['string', 'max:80'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.emplacement_id' => ['sometimes', 'nullable', 'uuid'],
            'lignes.*.prix_unitaire' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,4'],
        ];
    }
}
