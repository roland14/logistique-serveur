<?php

namespace App\Commun\Http;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as RequeteSql;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Listes paginées : ?page=1&taille=50 (taille 200 au plus).
 * Réponse : {"elements": [...], "total": 123, "page": 1, "taille": 50}
 * Accepte une requête Eloquent (modèles) ou une requête SQL directe (lignes calculées, regroupements).
 */
class Pagination
{
    public static function reponse(Builder|RequeteSql $requete, Request $request, callable $transformer, int $tailleParDefaut = 50): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $taille = min(200, max(1, (int) $request->query('taille', $tailleParDefaut)));
        $resultat = $requete->paginate(perPage: $taille, page: $page);

        return response()->json([
            'elements' => collect($resultat->items())->map($transformer)->values(),
            'total' => $resultat->total(),
            'page' => $page,
            'taille' => $taille,
        ]);
    }
}
