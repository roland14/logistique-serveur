<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Services\Tracabilite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/stock/series, /v1/stock/series/trace/{numero}, /v1/stock/lots */
class TracabiliteController
{
    public function __construct(private readonly Tracabilite $tracabilite) {}

    public function series(Request $request): JsonResponse
    {
        $f = $request->validate([
            'article_id' => ['nullable', 'uuid'],
            'site_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:EN_STOCK,EN_TRANSIT,SORTI,REBUT,PERDU,HORS_STOCK'],
            'recherche' => ['nullable', 'string', 'max:80'],
        ]);

        return Pagination::reponse($this->tracabilite->series(Connecte::depuis($request), $f), $request,
            fn ($x) => Tracabilite::serie($x));
    }

    public function trace(Request $request, string $numero): JsonResponse
    {
        return response()->json($this->tracabilite->tracer(Connecte::depuis($request), $numero));
    }

    public function lots(Request $request): JsonResponse
    {
        $f = $request->validate([
            'article_id' => ['nullable', 'uuid'],
            'site_id' => ['nullable', 'uuid'],
            'perimes_dans_jours' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ]);

        return response()->json($this->tracabilite->lots(Connecte::depuis($request), $f));
    }
}
