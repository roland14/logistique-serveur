<?php

namespace App\Modules\Administration\Http\Controllers;

use App\Modules\Administration\Services\Suppressions;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SuppressionsController
{
    public function __construct(private readonly Suppressions $suppressions) {}

    public function apercuBon(Request $request, string $piece): JsonResponse
    {
        return response()->json($this->suppressions->apercuBon(Connecte::depuis($request), $piece));
    }

    public function supprimerBon(Request $request, string $piece): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:5', 'max:250']]);

        return response()->json($this->suppressions->supprimerBon(Connecte::depuis($request), $piece, trim($d['motif'])));
    }

    public function apercuArticle(Request $request, string $article): JsonResponse
    {
        return response()->json($this->suppressions->apercuArticle(Connecte::depuis($request), $article));
    }

    public function supprimerArticle(Request $request, string $article): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:5', 'max:250']]);

        return response()->json($this->suppressions->supprimerArticle(Connecte::depuis($request), $article, trim($d['motif'])));
    }
}
