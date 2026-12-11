<?php

namespace App\Modules\Accueil\Http\Controllers;

use App\Modules\Accueil\Services\AFaire;
use App\Modules\Accueil\Services\Recherche;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** /v1/accueil et /v1/recherche : ce que la personne a à faire, et la barre de recherche / scan. */
class AccueilController
{
    /** ?site_id= (facultatif : sans site, tous les sites de la personne) */
    public function accueil(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['nullable', 'uuid']]);

        return response()->json(AFaire::pour(Connecte::depuis($request), $d['site_id'] ?? null));
    }

    /** ?q= (2 caractères au moins : référence, code-barres, n° de série, n° de bon, immatriculation…)&site_id= */
    public function recherche(Request $request): JsonResponse
    {
        $d = $request->validate(['q' => ['required', 'string', 'min:2', 'max:120'], 'site_id' => ['nullable', 'uuid']]);

        return response()->json(Recherche::executer(Connecte::depuis($request), $d['q'], $d['site_id'] ?? null));
    }

    /** Sites actifs vers lesquels on peut expédier un transfert (code et nom seulement). */
    public function destinations(): JsonResponse
    {
        return response()->json(DB::table('socle.sites')->where('actif', true)->orderBy('code')->get(['id', 'code', 'nom']));
    }
}
