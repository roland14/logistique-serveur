<?php

namespace App\Modules\Catalogue\Http\Requests;

use App\Modules\Catalogue\Models\Famille;
use App\Modules\Catalogue\Models\Unite;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Création (POST) ou modification (PATCH) d'un article. La référence ne se modifie pas. */
class ArticleRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');
        $requis = $creation ? 'required' : 'sometimes';

        return [
            'reference' => $creation ? ['required', 'string', 'max:40'] : ['prohibited'],
            'designation' => [$requis, 'string', 'min:2', 'max:250'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'famille_id' => ['sometimes', 'nullable', 'uuid', Rule::exists(Famille::class, 'id')],
            'unite_id' => [$requis, 'uuid', Rule::exists(Unite::class, 'id')],
            'type_article' => ['sometimes', 'in:CONSOMMABLE,EQUIPEMENT,OUTILLAGE,PIECE_VEHICULE'],
            'mode_suivi' => ['sometimes', 'in:AUCUN,SERIE,LOT'],
            'perissable' => ['sometimes', 'boolean'],
            'code_barres' => ['sometimes', 'nullable', 'string', 'max:60'],
            'marque' => ['sometimes', 'nullable', 'string', 'max:80'],
            'modele' => ['sometimes', 'nullable', 'string', 'max:80'],
            'reference_fabricant' => ['sometimes', 'nullable', 'string', 'max:80'],
            'actif' => $creation ? ['prohibited'] : ['sometimes', 'boolean'],
            'codes' => $creation ? ['sometimes', 'array', 'max:20'] : ['prohibited'],
            'codes.*.code' => ['required', 'string', 'max:60'],
            'codes.*.origine' => ['sometimes', 'in:ANCIEN,FOURNISSEUR,CODE_BARRES,AUTRE'],
            'codes.*.commentaire' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'reference.prohibited' => "La référence d'un article ne se modifie pas : ajoutez plutôt un code alternatif.",
            'codes.prohibited' => 'Les codes alternatifs se gèrent avec /codes.',
        ];
    }
}
