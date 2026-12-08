<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Catalogue\Http\Requests\FamilleRequest;
use App\Modules\Catalogue\Models\Famille;
use App\Modules\Catalogue\Services\Catalogue;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/catalogue/familles : arbre famille > sous-famille. */
class FamillesController
{
    public function __construct(private readonly Catalogue $catalogue) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->catalogue->arbreFamilles($request->boolean('actives_seulement', true)));
    }

    public function store(FamilleRequest $request): JsonResponse
    {
        return response()->json(self::sortie($this->catalogue->creerFamille(Connecte::depuis($request), $request->validated())), 201);
    }

    public function update(FamilleRequest $request, Famille $famille): JsonResponse
    {
        return response()->json(self::sortie($this->catalogue->modifierFamille(Connecte::depuis($request), $famille, $request->validated())));
    }

    private static function sortie(Famille $f): array
    {
        return ['id' => $f->id, 'code' => $f->code, 'nom' => $f->nom, 'parent_id' => $f->parent_id, 'actif' => $f->actif];
    }
}
