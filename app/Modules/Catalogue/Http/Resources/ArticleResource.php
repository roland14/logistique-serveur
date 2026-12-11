<?php

namespace App\Modules\Catalogue\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Article. Charger « famille » et « unite » ; pour la fiche complète, charger aussi « codes » et appeler ->complet().
 */
class ArticleResource extends JsonResource
{
    private bool $complet = false;

    public function complet(): self
    {
        $this->complet = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $resume = [
            'id' => $this->id,
            'reference' => $this->reference,
            'designation' => $this->designation,
            'unite' => ['id' => $this->unite->id, 'code' => $this->unite->code, 'decimales' => $this->unite->decimales],
            'famille' => $this->famille ? ['id' => $this->famille->id, 'code' => $this->famille->code, 'nom' => $this->famille->nom] : null,
            // Fournisseur habituel (relation chargée par les listes et la fiche ; sinon seulement son identifiant)
            'fournisseur' => $this->relationLoaded('fournisseur')
                ? ($this->fournisseur ? ['id' => $this->fournisseur->id, 'code' => $this->fournisseur->code, 'nom' => $this->fournisseur->nom] : null)
                : ($this->fournisseur_id ? ['id' => $this->fournisseur_id] : null),
            'type_article' => $this->type_article,
            'mode_suivi' => $this->mode_suivi,
            'actif' => $this->actif,
        ];
        if (! $this->complet) {
            return $resume;
        }

        return [
            ...$resume,
            'description' => $this->description,
            'perissable' => $this->perissable,
            'code_barres' => $this->code_barres,
            'marque' => $this->marque,
            'modele' => $this->modele,
            'reference_fabricant' => $this->reference_fabricant,
            'codes' => $this->codes->map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'origine' => $c->origine,
                                                     'commentaire' => $c->commentaire])->values(),
            'cree_le' => $this->cree_le?->toIso8601String(),
            'modifie_le' => $this->modifie_le?->toIso8601String(),
        ];
    }
}
