<?php

namespace App\Modules\Socle\Http\Controllers;

use App\Modules\Socle\Http\Requests\DirectionRequest;
use App\Modules\Socle\Http\Resources\DirectionResource;
use App\Modules\Socle\Models\Direction;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Referentiels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/directions : directions et services demandeurs. */
class DirectionsController
{
    public function __construct(private readonly Referentiels $referentiels) {}

    public function index(Request $request): JsonResponse
    {
        $requete = Direction::query()->orderBy('nom');
        if ($request->boolean('actives_seulement', true)) {
            $requete->where('actif', true);
        }

        return response()->json(DirectionResource::collection($requete->get())->resolve());
    }

    public function store(DirectionRequest $request): JsonResponse
    {
        $d = $this->referentiels->creerDirection(Connecte::depuis($request), $request->validated());

        return response()->json((new DirectionResource($d))->resolve(), 201);
    }

    public function update(DirectionRequest $request, Direction $direction): JsonResponse
    {
        $d = $this->referentiels->modifierDirection(Connecte::depuis($request), $direction, $request->validated());

        return response()->json((new DirectionResource($d))->resolve());
    }
}
