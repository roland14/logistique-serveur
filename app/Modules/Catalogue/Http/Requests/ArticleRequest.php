<?php

namespace App\Modules\Catalogue\Http\Requests;

use App\Modules\Achats\Models\Fournisseur;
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
            // Vide à la création : référence automatique (préfixe famille + sous-famille + numéro, ex. II001)
            'reference' => $creation ? ['nullable', 'string', 'max:40'] : ['prohibited'],
            'designation' => [$requis, 'string', 'min:2', 'max:250'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            // Obligatoire à la création : une sous-famille (une famille seule -> sa sous-famille « GÉNÉRAL »)
            'famille_id' => $creation ? ['required', 'uuid', Rule::exists(Famille::class, 'id')] : ['sometimes', 'uuid', Rule::exists(Famille::class, 'id')],
            // Fournisseur habituel : obligatoire pour un nouvel article
            'fournisseur_id' => $creation ? ['required', 'uuid', Rule::exists(Fournisseur::class, 'id')] : ['sometimes', 'nullable', 'uuid', Rule::exists(Fournisseur::class, 'id')],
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
