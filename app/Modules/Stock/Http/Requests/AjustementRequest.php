<?php

namespace App\Modules\Stock\Http\Requests;

use App\Modules\Stock\Models\Piece;
use Illuminate\Foundation\Http\FormRequest;

/** Bon d'ajustement : quantité positive (entrée) ou négative (sortie), motif obligatoire. */
class AjustementRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'site_id' => ['required', 'uuid'],
            'nature' => ['required', 'in:'.implode(',', array_keys(Piece::NATURES_AJUSTEMENT))],
            'motif' => ['required', 'string', 'min:5', 'max:250'],
            'date_piece' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'reference_externe' => ['sometimes', 'nullable', 'string', 'max:80'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lignes' => ['required', 'array', 'min:1', 'max:500'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.lot' => ['sometimes', 'nullable', 'string', 'max:60'],
            'lignes.*.date_peremption' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lignes.*.series' => ['sometimes', 'array', 'max:1000'],
            'lignes.*.series.*' => ['string', 'max:80'],
            'lignes.*.quantite' => ['required', 'numeric', 'not_in:0', 'min:-99999999999', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.emplacement_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }
}
