<?php

namespace App\Modules\Rapports\Http\Controllers;

use App\Modules\Rapports\Services\Rapports;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class RapportsController
{
    public function __construct(private readonly Rapports $rapports) {}

    public function index(): JsonResponse
    {
        return response()->json($this->rapports->liste());
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['nom' => ['required', 'string', 'min:3', 'max:120']]);

        return response()->json($this->rapports->creer($d), 201);
    }

    public function consommation(Request $request, string $rapport): JsonResponse
    {
        return response()->json($this->rapports->consommation(Connecte::depuis($request), $rapport));
    }

    public function synthese(Request $request): JsonResponse
    {
        $f = $request->validate([
            'famille_id' => ['nullable', 'uuid'], 'sous_famille_id' => ['nullable', 'uuid'],
            'criticite' => ['nullable', 'in:URGENT,NECESSAIRE,SATISFAISANT,SANS_CONSOMMATION'],
            'depuis' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        return response()->json($this->rapports->synthese(Connecte::depuis($request), $f));
    }

    public function ajouter(Request $request, string $rapport): JsonResponse
    {
        $d = $request->validate(['article_ids' => ['required', 'array', 'min:1', 'max:500'], 'article_ids.*' => ['uuid']]);

        return response()->json(['ajoutes' => $this->rapports->ajouterArticles($rapport, $d['article_ids'])]);
    }

    public function retirer(string $rapport, string $article): Response
    {
        $this->rapports->retirerArticle($rapport, $article);

        return response()->noContent();
    }
}
