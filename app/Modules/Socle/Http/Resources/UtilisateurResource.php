<?php

namespace App\Modules\Socle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UtilisateurResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'identifiant' => $this->identifiant,
            'nom_complet' => $this->nom_complet,
            'email' => $this->email,
            'telephone' => $this->telephone,
            'fonction' => $this->fonction,
            'actif' => $this->actif,
            'doit_changer_mdp' => $this->doit_changer_mdp,
            'verrouille_jusqu' => $this->verrouille_jusqu?->toIso8601String(),
            'derniere_connexion' => $this->derniere_connexion?->toIso8601String(),
            'cree_le' => $this->cree_le?->toIso8601String(),
        ];
    }
}
