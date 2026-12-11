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
 *
 * Une seule requête SQL au lieu de deux (comptage + page) : le total vient de « count(*) over () »,
 * calculé par PostgreSQL en même temps que la page. La base étant distante, c'est un aller-retour réseau de moins
 * pour chaque liste. Les requêtes avec DISTINCT ou UNION gardent l'ancienne méthode (le total y serait faux).
 */
class Pagination
{
    private const TOTAL = '__total_pagination';

    public static function reponse(Builder|RequeteSql $requete, Request $request, callable $transformer, int $tailleParDefaut = 50): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $taille = min(200, max(1, (int) $request->query('taille', $tailleParDefaut)));

        [$elements, $total] = self::enUneFois($requete, $page, $taille) ?? self::enDeuxFois($requete, $page, $taille);

        return response()->json([
            'elements' => collect($elements)->map($transformer)->values(),
            'total' => $total,
            'page' => $page,
            'taille' => $taille,
        ]);
    }

    /** @return array{0: iterable, 1: int}|null */
    private static function enUneFois(Builder|RequeteSql $requete, int $page, int $taille): ?array
    {
        $base = $requete instanceof Builder ? $requete->getQuery() : $requete;
        if ($base->distinct || $base->unions || $base->aggregate) {
            return null;
        }
        $q = clone $requete;
        $qBase = $q instanceof Builder ? $q->getQuery() : $q;
        if (empty($qBase->columns)) {
            // Sans colonnes choisies, « select * » doit rester : on le dit explicitement avant d'ajouter le total.
            $qBase->columns = [$q instanceof Builder ? $q->getModel()->getTable().'.*' : '*'];
        }
        $qBase->selectRaw('count(*) over () as '.self::TOTAL);
        $lignes = $q->forPage($page, $taille)->get();

        if ($lignes->isEmpty()) {
            // Page au-delà de la fin (ou liste vide) : on compte à part, seulement dans ce cas.
            $compter = $requete instanceof Builder ? (clone $requete)->toBase() : clone $requete;

            return [[], $page === 1 ? 0 : $compter->getCountForPagination()];
        }
        $total = (int) data_get($lignes->first(), self::TOTAL);
        foreach ($lignes as $ligne) {
            if (is_object($ligne) && method_exists($ligne, 'offsetUnset')) {
                $ligne->offsetUnset(self::TOTAL);
            } else {
                unset($ligne->{self::TOTAL});
            }
        }

        return [$lignes->all(), $total];
    }

    /** @return array{0: iterable, 1: int} */
    private static function enDeuxFois(Builder|RequeteSql $requete, int $page, int $taille): array
    {
        $resultat = $requete->paginate(perPage: $taille, page: $page);

        return [$resultat->items(), $resultat->total()];
    }
}
