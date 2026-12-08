<?php

namespace App\Modules\Demandes\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Approbation : sans lignes, tout est approuvé tel que demandé ; sinon quantité approuvée par ligne (0 = refusée). */
class ApprobationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:250'],
            'lignes' => ['sometimes', 'array', 'max:200'],
            'lignes.*.ligne_id' => ['required', 'uuid', 'distinct'],
            'lignes.*.quantite_approuvee' => ['required', 'numeric', 'min:0', 'max:99999999999', 'decimal:0,3'],
        ];
    }
}
