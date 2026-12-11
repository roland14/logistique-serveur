<?php

namespace App\Modules\Catalogue\Http\Requests;

use App\Modules\Catalogue\Services\Conditionnements;

/**
 * Pour les formulaires à lignes : une ligne peut donner « conditionnement_id » et « nombre » au lieu de « quantite ».
 * La quantité en unité de base est calculée avant la validation ; le reste du traitement ne change pas.
 */
trait SaisieParConditionnement
{
    protected function prepareForValidation(): void
    {
        $lignes = $this->input('lignes');
        if (is_array($lignes)) {
            $this->merge(['lignes' => Conditionnements::convertir($lignes, $this->articleDeLaLigne())]);
        }
    }

    /** Article d'une ligne qui ne cite pas d'article (ligne de bon de commande…) ; null : la ligne cite article_id. */
    protected function articleDeLaLigne(): ?callable
    {
        return null;
    }

    /** Règles des deux champs, pour les garder dans les données validées. */
    protected static function reglesConditionnement(): array
    {
        return [
            'lignes.*.conditionnement_id' => ['sometimes', 'nullable', 'uuid'],
            'lignes.*.nombre' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.quantite_par_conditionnement' => ['sometimes', 'nullable', 'numeric'],
        ];
    }
}
