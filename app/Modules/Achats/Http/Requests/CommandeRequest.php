<?php

namespace App\Modules\Achats\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Saisie (POST) ou modification avant validation (PATCH) d'un bon de commande. */
class CommandeRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');
        $requis = $creation ? 'required' : 'sometimes';

        return [
            'site_id' => $creation ? ['required', 'uuid'] : ['prohibited'],
            'fournisseur_id' => [$requis, 'uuid'],
            'objet' => [$requis, 'string', 'min:3', 'max:250'],
            'date_livraison_prevue' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'devise' => ['sometimes', 'in:XAF,EUR,USD'],
            'reference_fournisseur' => ['sometimes', 'nullable', 'string', 'max:60'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lignes' => [$requis, 'array', 'min:1', 'max:300'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.prix_unitaire' => ['sometimes', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,2'],
            'lignes.*.commentaire' => ['sometimes', 'nullable', 'string', 'max:250'],
        ];
    }
}
