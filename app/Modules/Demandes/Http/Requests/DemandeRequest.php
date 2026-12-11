<?php

namespace App\Modules\Demandes\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Saisie d'une demande de matériel. */
class DemandeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'site_id' => ['required', 'uuid'],
            // Un demandeur de la liste (direction, département et localité repris de sa fiche), ou un nom libre
            'demandeur_id' => ['sometimes', 'nullable', 'uuid'],
            'departement_id' => ['sometimes', 'nullable', 'uuid'],
            'direction_id' => ['required_without:demandeur_id', 'nullable', 'uuid'],
            'demandeur' => ['required_without:demandeur_id', 'nullable', 'string', 'min:2', 'max:150'],
            'service' => ['sometimes', 'nullable', 'string', 'max:150'],
            'objet' => ['required', 'string', 'min:3', 'max:250'],
            'priorite' => ['sometimes', 'in:NORMALE,URGENTE'],
            'date_souhaitee' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'canal' => ['sometimes', 'in:MAGASIN,DIRECTION'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lignes' => ['required', 'array', 'min:1', 'max:200'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.commentaire' => ['sometimes', 'nullable', 'string', 'max:250'],
        ];
    }
}
