<?php

namespace App\Modules\Achats\Http\Requests;

use App\Modules\Catalogue\Http\Requests\SaisieParConditionnement;
use Illuminate\Foundation\Http\FormRequest;

/** Réception d'une livraison fournisseur sur un bon de commande. */
class ReceptionCommandeRequest extends FormRequest
{
    use SaisieParConditionnement;

    /** Une ligne de réception cite la ligne du bon de commande : c'est elle qui donne l'article. */
    protected function articleDeLaLigne(): ?callable
    {
        return fn (array $l) => is_string($l['ligne_id'] ?? null) && \Illuminate\Support\Str::isUuid($l['ligne_id'])
            ? \Illuminate\Support\Facades\DB::table('achats.lignes')->where('id', $l['ligne_id'])->value('article_id') : null;
    }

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
            ...self::reglesConditionnement(),
        ];
    }
}
