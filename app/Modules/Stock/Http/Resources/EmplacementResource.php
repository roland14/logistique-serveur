<?php

namespace App\Modules\Stock\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmplacementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'site_id' => $this->site_id,
            'code' => $this->code,
            'libelle' => $this->libelle,
            'type_emplacement' => $this->type_emplacement,
            'ordre_prelevement' => $this->ordre_prelevement,
            'actif' => $this->actif,
        ];
    }
}
