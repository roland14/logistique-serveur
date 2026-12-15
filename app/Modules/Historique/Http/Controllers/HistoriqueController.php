<?php

namespace App\Modules\Historique\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Historique\Services\HistoriqueExcel;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HistoriqueController
{
    public function __construct(private readonly HistoriqueExcel $historique) {}

    public function resume(Request $request): JsonResponse
    {
        return response()->json($this->historique->resume(Connecte::depuis($request)));
    }

    /** ?site_id= facultatif, &page=, &taille= */
    public function article(Request $request, string $article): JsonResponse
    {
        $d = $request->validate(['site_id' => ['nullable', 'uuid']]);

        return Pagination::reponse($this->historique->requeteArticle(Connecte::depuis($request), $article, $d['site_id'] ?? null),
            $request, fn ($r) => HistoriqueExcel::enTableau($r), 25);
    }
}
