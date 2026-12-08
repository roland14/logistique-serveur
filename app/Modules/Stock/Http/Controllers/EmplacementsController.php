<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Http\Requests\EmplacementRequest;
use App\Modules\Stock\Http\Resources\EmplacementResource;
use App\Modules\Stock\Models\Emplacement;
use App\Modules\Stock\Services\Emplacements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/stock/sites/{site}/emplacements et /v1/stock/emplacements/{emplacement} */
class EmplacementsController
{
    public function __construct(private readonly Emplacements $emplacements) {}

    public function index(Request $request, Site $site): JsonResponse
    {
        $liste = $this->emplacements->lister(Connecte::depuis($request), $site, $request->boolean('actifs_seulement'));

        return response()->json(EmplacementResource::collection($liste)->resolve());
    }

    public function store(EmplacementRequest $request, Site $site): JsonResponse
    {
        $e = $this->emplacements->creer(Connecte::depuis($request), $site, $request->validated());

        return response()->json((new EmplacementResource($e))->resolve(), 201);
    }

    public function update(EmplacementRequest $request, Emplacement $emplacement): JsonResponse
    {
        $e = $this->emplacements->modifier(Connecte::depuis($request), $emplacement, $request->validated());

        return response()->json((new EmplacementResource($e))->resolve());
    }
}
