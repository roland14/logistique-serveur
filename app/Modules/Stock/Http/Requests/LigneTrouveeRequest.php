<?php

namespace App\Modules\Stock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Article trouvé sur place, absent de la feuille de comptage. */
class LigneTrouveeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'article_id' => ['required', 'uuid'],
            'emplacement_id' => ['required', 'uuid'],
            'lot' => ['sometimes', 'nullable', 'string', 'max:60'],
            'date_peremption' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'quantite_comptee' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'series' => ['sometimes', 'array', 'max:1000'],
            'series.*' => ['string', 'max:80'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:250'],
        ];
    }
}
