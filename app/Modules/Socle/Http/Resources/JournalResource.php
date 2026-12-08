<?php

namespace App\Modules\Socle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Entrée du journal d'audit. Charger « utilisateur ». */
class JournalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'horodatage' => $this->horodatage?->toIso8601String(),
            'utilisateur_id' => $this->utilisateur_id,
            'utilisateur' => $this->utilisateur?->nom_complet,
            'action' => $this->action,
            'entite' => $this->entite,
            'entite_id' => $this->entite_id,
            'avant' => $this->avant,
            'apres' => $this->apres,
            'adresse_ip' => $this->adresse_ip,
            'requete_id' => $this->requete_id,
        ];
    }
}
