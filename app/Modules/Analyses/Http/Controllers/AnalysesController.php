<?php

namespace App\Modules\Analyses\Http\Controllers;

use App\Modules\Analyses\Services\Analyses;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/analyses : résultats du module d'analyse M10, par site. */
class AnalysesController
{
    public function __construct(private readonly Analyses $analyses) {}

    public function etat(): JsonResponse
    {
        return response()->json(Analyses::etat());
    }

    public function tableauDeBord(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['nullable', 'uuid']]);

        return response()->json($this->analyses->tableauDeBord(Connecte::depuis($request), $d['site_id'] ?? null));
    }

    /** ?site_id=&classe_abc=A|B|C&classe_xyz=X|Y|Z */
    public function classification(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['nullable', 'uuid'], 'classe_abc' => ['nullable', 'in:A,B,C'], 'classe_xyz' => ['nullable', 'in:X,Y,Z']]);

        return response()->json($this->analyses->classification(Connecte::depuis($request), $d['site_id'] ?? null, $d));
    }

    /** ?site_id=&article_id= : historique, prévision, classe, couverture et seuil recommandé d'un article */
    public function article(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['nullable', 'uuid'], 'article_id' => ['required', 'uuid']]);

        return response()->json($this->analyses->article(Connecte::depuis($request), $d['site_id'] ?? null, $d['article_id']));
    }

    /** ?site_id=&dormants=1|&rupture=1 */
    public function couverture(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['nullable', 'uuid'], 'dormants' => ['nullable', 'boolean'], 'rupture' => ['nullable', 'boolean']]);

        return response()->json($this->analyses->couverture(Connecte::depuis($request), $d['site_id'] ?? null,
            ['dormants' => $request->boolean('dormants'), 'rupture' => $request->boolean('rupture')]));
    }

    /** ?site_id=&a_revoir=1 */
    public function seuils(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['nullable', 'uuid'], 'a_revoir' => ['nullable', 'boolean']]);

        return response()->json($this->analyses->seuilsRecommandes(Connecte::depuis($request), $d['site_id'] ?? null, $request->boolean('a_revoir')));
    }

    public function appliquerSeuils(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['required', 'uuid'], 'article_ids' => ['required', 'array', 'min:1', 'max:500'],
            'article_ids.*' => ['uuid']]);

        return response()->json($this->analyses->appliquerSeuils(Connecte::depuis($request), strtolower($d['site_id']),
            array_map('strtolower', $d['article_ids'])));
    }

    public function parc(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['nullable', 'uuid']]);

        return response()->json($this->analyses->parc(Connecte::depuis($request), $d['site_id'] ?? null));
    }
}
