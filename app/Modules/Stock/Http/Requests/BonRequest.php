<?php

namespace App\Modules\Stock\Http\Requests;

use App\Modules\Catalogue\Http\Requests\SaisieParConditionnement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/** Champs communs aux bons d'entrée et de sortie. */
abstract class BonRequest extends FormRequest
{
    use SaisieParConditionnement;

    /** @return array<string, array<int, string>> */
    protected function communes(): array
    {
        return [
            'site_id' => ['required', 'uuid'],
            'date_piece' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'direction_id' => ['sometimes', 'nullable', 'uuid'],
            'demandeur' => ['sometimes', 'nullable', 'string', 'max:150'],
            'projet' => ['sometimes', 'nullable', 'string', 'max:120'],
            // Usage du matériel (raccordement, maintenance…) : liste gérée à l'écran
            'emploi_id' => ['sometimes', 'nullable', 'uuid', function (string $champ, mixed $v, \Closure $echec) {
                if ($v !== null && ! DB::table('stock.emplois')->where('id', $v)->exists()) {
                    $echec('Emploi inconnu.');
                }
            }],
            'fournisseur' => ['sometimes', 'nullable', 'string', 'max:150'],
            'fournisseur_id' => ['sometimes', 'nullable', 'uuid'],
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
            ...self::reglesConditionnement(),
        ];
    }
}
