<?php

namespace App\Modules\Transport\Http\Requests;

use App\Modules\Stock\Http\Requests\ExpeditionRequest;

/** Nivellement : le transfert (articles, quantités, lots, séries) et son transport (date, colis, poids). */
class NivellementRequest extends ExpeditionRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'date_prevue' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'nb_colis' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'poids_kg' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:99999999'],
            'contact' => ['sometimes', 'nullable', 'string', 'max:150'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
        ];
    }
}
