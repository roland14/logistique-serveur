<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Http\Requests\ClotureRequest;
use App\Modules\Stock\Services\Clotures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/stock/clotures : liste, contrôles préalables (?date=), clôture. */
class CloturesController
{
    public function __construct(private readonly Clotures $clotures) {}

    public function index(): JsonResponse
    {
        return response()->json($this->clotures->lister());
    }

    public function controles(Request $request): JsonResponse
    {
        $f = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return response()->json($this->clotures->controles(Connecte::depuis($request), $f['date']));
    }

    public function store(ClotureRequest $request): JsonResponse
    {
        return response()->json($this->clotures->cloturer(Connecte::depuis($request), $request->validated()), 201);
    }
}
