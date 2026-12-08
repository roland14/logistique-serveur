<?php

namespace App\Modules\Socle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Un droit : rôle + sites (ou tous les sites) + période. Charger « role » et « sites » avant. */
class AffectationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'role_id' => $this->role_id,
            'role_code' => $this->role->code,
            'role_nom' => $this->role->nom,
            'tous_sites' => $this->tous_sites,
            'sites' => $this->sites->sortBy('code')->values()->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'nom' => $s->nom]),
            'date_debut' => $this->date_debut->toDateString(),
            'date_fin' => $this->date_fin?->toDateString(),
            'en_cours' => $this->estEnCours(),
            'motif' => $this->motif,
        ];
    }
}
