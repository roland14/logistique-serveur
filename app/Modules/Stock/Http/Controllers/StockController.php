<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Controle;
use App\Modules\Stock\Services\Seuils;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** État du stock, emplacements d'un article, fiche de stock. */
class StockController
{
    public function __construct(private readonly Consultation $consultation) {}

    /** ?site_id=&recherche=&famille_id=&avec_zero=0|1&page=&taille= */
    public function etat(Request $request): JsonResponse
    {
        $f = $request->validate([
            'site_id' => ['nullable', 'uuid'],
            'recherche' => ['nullable', 'string', 'max:100'],
            'famille_id' => ['nullable', 'uuid'],
            'avec_zero' => ['nullable', 'boolean'],
        ]);
        $f['avec_zero'] = $request->boolean('avec_zero');

        return Pagination::reponse($this->consultation->etat(Connecte::depuis($request), $f), $request,
            fn ($r) => Consultation::ligneEtat($r));
    }

    /** ?site_id= (obligatoire) */
    public function emplacements(Request $request, Article $article): JsonResponse
    {
        $f = $request->validate(['site_id' => ['required', 'uuid']]);

        return response()->json($this->consultation->parEmplacement(Connecte::depuis($request), $article, $f['site_id']));
    }

    /** ?site_id= (obligatoire) &du=&au= */
    public function fiche(Request $request, Article $article): JsonResponse
    {
        $f = $request->validate([
            'site_id' => ['required', 'uuid'],
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:du'],
        ]);

        return response()->json($this->consultation->fiche(Connecte::depuis($request), $article, $f['site_id'],
            $f['du'] ?? null, $f['au'] ?? null));
    }

    /** ?article_id= (obligatoire) &site_id= */
    public function disponible(Request $request): JsonResponse
    {
        $f = $request->validate(['article_id' => ['required', 'uuid'], 'site_id' => ['nullable', 'uuid']]);
        $article = Article::find($f['article_id']) ?? abort(404);

        return response()->json($this->consultation->disponible(Connecte::depuis($request), $article, $f['site_id'] ?? null));
    }

    /** Audit : ?site_id=&jours_transit=7 */
    public function controle(Request $request, Controle $controle): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'jours_transit' => ['nullable', 'integer', 'min:1', 'max:365']]);

        return response()->json($controle->rapport(Connecte::depuis($request), $f['site_id'] ?? null, (int) ($f['jours_transit'] ?? 7)));
    }

    /** ?site_id= */
    public function valorisation(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid']]);

        return response()->json($this->consultation->valorisation(Connecte::depuis($request), $f['site_id'] ?? null));
    }

    /** ?site_id= (obligatoire) &sous_minimum=1 */
    public function seuils(Request $request, Seuils $seuils): JsonResponse
    {
        $f = $request->validate(['site_id' => ['required', 'uuid'], 'sous_minimum' => ['nullable', 'boolean']]);

        return response()->json($seuils->lister(Connecte::depuis($request), $f['site_id'], $request->boolean('sous_minimum')));
    }

    public function definirSeuils(Request $request, Seuils $seuils): JsonResponse
    {
        $d = $request->validate(['site_id' => ['required', 'uuid'], 'article_id' => ['required', 'uuid'],
            'minimum' => ['required', 'numeric', 'min:0', 'max:99999999999', 'decimal:0,3'],
            'maximum' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3']]);

        return response()->json($seuils->definir(Connecte::depuis($request), $d));
    }

    public function supprimerSeuils(Request $request, Seuils $seuils): JsonResponse
    {
        $d = $request->validate(['site_id' => ['required', 'uuid'], 'article_id' => ['required', 'uuid']]);
        $seuils->supprimer(Connecte::depuis($request), $d['site_id'], $d['article_id']);

        return response()->json(null, 204);
    }
}
