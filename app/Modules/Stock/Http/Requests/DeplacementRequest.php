<?php

namespace App\Modules\Stock\Http\Requests;

use App\Modules\Stock\Models\Piece;
use Illuminate\Foundation\Http\FormRequest;

/** Déplacement interne, mise en quarantaine ou libération de quarantaine. */
class DeplacementRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'site_id' => ['required', 'uuid'],
            'nature' => ['sometimes', 'in:'.implode(',', array_keys(Piece::NATURES_DEPLACEMENT))],
            'motif' => ['sometimes', 'nullable', 'string', 'max:250'],
            'date_piece' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lignes' => ['required', 'array', 'min:1', 'max:500'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.lot' => ['sometimes', 'nullable', 'string', 'max:60'],
            'lignes.*.date_peremption' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lignes.*.series' => ['sometimes', 'array', 'max:1000'],
            'lignes.*.series.*' => ['string', 'max:80'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.emplacement_depart_id' => ['required', 'uuid'],
            'lignes.*.emplacement_arrivee_id' => ['required', 'uuid'],
        ];
    }
}
