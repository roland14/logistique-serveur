<?php

namespace App\Modules\Stock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Saisie du comptage (plusieurs lignes à la fois ; une ligne peut être recomptée tant que l'inventaire est en cours). */
class ComptageRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'lignes' => ['required', 'array', 'min:1', 'max:2000'],
            'lignes.*.ligne_id' => ['required', 'uuid', 'distinct'],
            'lignes.*.quantite_comptee' => ['required', 'numeric', 'min:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.series' => ['sometimes', 'array', 'max:1000'],
            'lignes.*.series.*' => ['string', 'max:80'],
            'lignes.*.commentaire' => ['sometimes', 'nullable', 'string', 'max:250'],
        ];
    }
}
