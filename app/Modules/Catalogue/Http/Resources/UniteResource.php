<?php

namespace App\Modules\Catalogue\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UniteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'code' => $this->code, 'nom' => $this->nom, 'decimales' => $this->decimales, 'actif' => $this->actif];
    }
}
