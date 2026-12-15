<?php

namespace App\Modules\Rapports\Http\Controllers;

use App\Modules\Rapports\Services\DetailRapport;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DetailRapportController
{
    public function __construct(private readonly DetailRapport $detail) {}

    /** GET /v1/rapports/detail?article_id=&quoi=entrees|sorties|autres|consommation|stock&site_id=&depuis= */
    public function __invoke(Request $request): JsonResponse
    {
        $d = $request->validate([
            'article_id' => ['required', 'uuid'],
            'quoi' => ['required', 'in:entrees,sorties,autres,consommation,stock'],
            'site_id' => ['nullable', 'uuid'],
            'depuis' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return response()->json($this->detail->detail(Connecte::depuis($request), $d['article_id'], $d['quoi'], $d['site_id'] ?? null,
            $d['depuis'] ?? null));
    }
}
