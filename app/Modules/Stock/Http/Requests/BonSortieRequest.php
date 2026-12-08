<?php

namespace App\Modules\Stock\Http\Requests;

/** Bon de sortie : sortie sur demande, consommation interne, rebut, retour fournisseur… */
class BonSortieRequest extends BonRequest
{
    public function rules(): array
    {
        return [
            ...$this->communes(),
            'nature' => ['sometimes', 'in:SORTIE_DEMANDE,CONSOMMATION_INTERNE,REBUT,RETOUR_FOURNISSEUR,AUTRE_SORTIE'],
            'beneficiaire' => ['sometimes', 'nullable', 'string', 'max:150'],
            'ignorer_reservations' => ['sometimes', 'boolean'],
        ];
    }
}
