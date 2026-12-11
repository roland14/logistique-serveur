<?php

namespace App\Modules\Socle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'nom' => $this->nom,
            'type_site' => $this->type_site,
            'localite' => $this->localite,
            'localite_id' => $this->localite_id,
            'adresse' => $this->adresse,
            'telephone' => $this->telephone,
            'actif' => $this->actif,
        ];
    }
}
