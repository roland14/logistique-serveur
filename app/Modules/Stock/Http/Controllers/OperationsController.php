<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Http\Requests\AjustementRequest;
use App\Modules\Stock\Http\Requests\DeplacementRequest;
use App\Modules\Stock\Services\Ajustements;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Deplacements;
use Illuminate\Http\JsonResponse;

/** Ajustements (AJ) et déplacements internes (DP, dont quarantaine). Réponse : le détail du bon créé. */
class OperationsController
{
    public function __construct(private readonly Consultation $consultation) {}

    public function ajustement(AjustementRequest $request, Ajustements $ajustements): JsonResponse
    {
        $c = Connecte::depuis($request);
        $p = $ajustements->saisir($c, $request->validated());

        return response()->json($this->consultation->bon($c, $p->id, verifierDroits: false), 201);
    }

    public function deplacement(DeplacementRequest $request, Deplacements $deplacements): JsonResponse
    {
        $c = Connecte::depuis($request);
        $p = $deplacements->saisir($c, $request->validated());

        return response()->json($this->consultation->bon($c, $p->id, verifierDroits: false), 201);
    }
}
