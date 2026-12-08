<?php

namespace App\Modules\Stock\Http\Requests;

/** Bon d'entrée : réception fournisseur, retour de chantier, récupération, stock initial… */
class BonEntreeRequest extends BonRequest
{
    public function rules(): array
    {
        return [
            ...$this->communes(),
            'nature' => ['sometimes', 'in:RECEPTION_FOURNISSEUR,RETOUR_CHANTIER,RECUPERATION,STOCK_INITIAL,AUTRE_ENTREE'],
            'numero_bl' => ['sometimes', 'nullable', 'string', 'max:60'],
        ];
    }
}
