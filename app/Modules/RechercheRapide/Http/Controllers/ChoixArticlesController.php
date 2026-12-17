<?php

namespace App\Modules\RechercheRapide\Http\Controllers;

use App\Commun\Texte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /v1/catalogue/articles/choix?recherche=&taille=15&d_abord= : articles actifs pour le champ « Chercher un article ».
 * d_abord=OUTILLAGE : les articles de ce type passent en tête ; types=OUTILLAGE,EQUIPEMENT : seulement ces types (prêts).
 * Même règle que la liste des articles (chaque mot doit apparaître, références qui commencent par la saisie en tête),
 * mais en une seule requête (unité, famille et fournisseur joints ; pas de comptage).
 */
class ChoixArticlesController
{
    public function __invoke(Request $request): JsonResponse
    {
        $d = $request->validate(['recherche' => ['required', 'string', 'min:1', 'max:100'], 'taille' => ['nullable', 'integer', 'min:1', 'max:50'],
            'd_abord' => ['nullable', 'in:CONSOMMABLE,EQUIPEMENT,OUTILLAGE,PIECE_VEHICULE'],
            'types' => ['nullable', 'string', 'max:80']]);
        $taille = (int) ($d['taille'] ?? 15);
        $q = DB::table('catalogue.articles as a')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->leftJoin('catalogue.familles as f', 'f.id', '=', 'a.famille_id')
            ->leftJoin('achats.fournisseurs as fo', 'fo.id', '=', 'a.fournisseur_id')
            ->where('a.actif', true);
        foreach (array_filter(explode(' ', Texte::pourRecherche($d['recherche']))) as $terme) {
            $q->where('a.texte_recherche', 'like', '%'.addcslashes($terme, '%_\\').'%');
        }
        if ($types = array_values(array_intersect(explode(',', strtoupper((string) ($d['types'] ?? ''))),
            ['CONSOMMABLE', 'EQUIPEMENT', 'OUTILLAGE', 'PIECE_VEHICULE']))) {
            $q->whereIn('a.type_article', $types);                  // un prêt ne propose que les outils
        }
        if ($type = $d['d_abord'] ?? null) {
            $q->orderByRaw('case when a.type_article = ? then 0 else 1 end', [$type]);
        }
        $lignes = $q->orderByRaw('case when a.reference like ? then 0 else 1 end', [addcslashes(Texte::code($d['recherche']), '%_\\').'%'])
            ->orderBy('a.reference')->limit($taille)
            ->get(['a.id', 'a.reference', 'a.designation', 'a.type_article', 'a.mode_suivi', 'a.actif',
                'u.id as unite_id', 'u.code as unite_code', 'u.decimales', 'f.id as famille_id', 'f.code as famille_code', 'f.nom as famille_nom',
                'fo.id as fournisseur_id', 'fo.code as fournisseur_code', 'fo.nom as fournisseur_nom']);

        $elements = $lignes->map(fn ($a) => [
            'id' => $a->id, 'reference' => $a->reference, 'designation' => $a->designation,
            'unite' => ['id' => $a->unite_id, 'code' => $a->unite_code, 'decimales' => (int) $a->decimales],
            'famille' => $a->famille_id ? ['id' => $a->famille_id, 'code' => $a->famille_code, 'nom' => $a->famille_nom] : null,
            'fournisseur' => $a->fournisseur_id ? ['id' => $a->fournisseur_id, 'code' => $a->fournisseur_code, 'nom' => $a->fournisseur_nom] : null,
            'type_article' => $a->type_article, 'mode_suivi' => $a->mode_suivi, 'actif' => (bool) $a->actif,
        ])->all();

        // Même forme qu'une page de liste, pour l'écran
        return response()->json(['elements' => $elements, 'total' => count($elements), 'page' => 1, 'taille' => $taille]);
    }
}
