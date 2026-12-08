<?php

namespace App\Modules\Socle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Rôle et ses permissions. Charger avec Role::avecDetails() (permissions et nombre d'attributions en cours). */
class RoleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'nom' => $this->nom,
            'description' => $this->description,
            'systeme' => $this->systeme,
            'permissions' => $this->codesPermissions(),
            'nb_utilisateurs' => (int) $this->nb_utilisateurs,
        ];
    }
}
