<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Catalogue\Http\Requests\UniteRequest;
use App\Modules\Catalogue\Http\Resources\UniteResource;
use App\Modules\Catalogue\Models\Unite;
use App\Modules\Catalogue\Services\Catalogue;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/catalogue/unites */
class UnitesController
{
    public function __construct(private readonly Catalogue $catalogue) {}

    public function index(Request $request): JsonResponse
    {
        $q = Unite::query()->orderBy('code')->when($request->boolean('actives_seulement', true), fn ($q) => $q->where('actif', true));

        return response()->json(UniteResource::collection($q->get())->resolve());
    }

    public function store(UniteRequest $request): JsonResponse
    {
        return response()->json((new UniteResource($this->catalogue->creerUnite(Connecte::depuis($request), $request->validated())))->resolve(), 201);
    }

    public function update(UniteRequest $request, Unite $unite): JsonResponse
    {
        return response()->json((new UniteResource($this->catalogue->modifierUnite(Connecte::depuis($request), $unite, $request->validated())))->resolve());
    }
}
