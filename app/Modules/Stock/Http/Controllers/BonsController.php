<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Http\Requests\AnnulationRequest;
use App\Modules\Stock\Http\Requests\BonEntreeRequest;
use App\Modules\Stock\Http\Requests\BonSortieRequest;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Mouvements;
use App\Modules\Stock\Services\RetoursSortie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Bons : saisie des entrées et sorties, annulation, liste et détail. */
class BonsController
{
    public function __construct(private readonly Mouvements $mouvements, private readonly Consultation $consultation) {}

    /** ?site_id=&type_piece=BE|BS|AN&statut=VALIDE|ANNULE&nature=&du=&au=&recherche=&page=&taille= */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'site_id' => ['nullable', 'uuid'],
            'type_piece' => ['nullable', 'in:BE,BS,AN,AJ,DP,BT,BR'],
            'statut' => ['nullable', 'in:VALIDE,ANNULE'],
            'nature' => ['nullable', 'string', 'max:30'],
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d'],
            'recherche' => ['nullable', 'string', 'max:100'],
        ]);

        return Pagination::reponse($this->consultation->bons(Connecte::depuis($request), $f), $request,
            fn ($p) => Consultation::resumeBon($p));
    }

    public function show(Request $request, string $piece): JsonResponse
    {
        return response()->json($this->consultation->bon(Connecte::depuis($request), $piece));
    }

    public function entree(BonEntreeRequest $request): JsonResponse
    {
        $c = Connecte::depuis($request);
        $p = $this->mouvements->saisirEntree($c, $request->validated());

        return response()->json($this->consultation->bon($c, $p->id, verifierDroits: false), 201);
    }

    public function sortie(BonSortieRequest $request): JsonResponse
    {
        $c = Connecte::depuis($request);
        $p = $this->mouvements->saisirSortie($c, $request->validated());

        return response()->json($this->consultation->bon($c, $p->id, verifierDroits: false), 201);
    }

    public function annuler(AnnulationRequest $request, string $piece): JsonResponse
    {
        $c = Connecte::depuis($request);
        $p = $this->mouvements->annuler($c, $piece, trim($request->validated('motif')));

        return response()->json($this->consultation->bon($c, $p->id, verifierDroits: false));
    }

    /** Ce qui peut encore revenir d'un bon de sortie (et les retours déjà faits). */
    public function retournable(Request $request, RetoursSortie $retours, string $piece): JsonResponse
    {
        return response()->json($retours->retournable(Connecte::depuis($request), $piece));
    }

    /** Retour en stock de matériel sorti et pas utilisé : bon d'entrée relié à la sortie. */
    public function retour(Request $request, RetoursSortie $retours, string $piece): JsonResponse
    {
        $d = $request->validate([
            'date_piece' => ['nullable', 'date'],
            'commentaire' => ['nullable', 'string', 'max:1000'],
            'emplacement_id' => ['nullable', 'uuid'],
            'lignes' => ['required', 'array', 'min:1', 'max:200'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['nullable', 'numeric', 'gt:0'],
            'lignes.*.series' => ['nullable', 'array', 'max:500'],
            'lignes.*.series.*' => ['string', 'max:60'],
            'lignes.*.lot' => ['nullable', 'string', 'max:60'],
            'lignes.*.etat' => ['nullable', 'in:BON,DEFECTUEUX'],
        ]);
        $c = Connecte::depuis($request);
        $r = $retours->rendre($c, $piece, $d);

        return response()->json($this->consultation->bon($c, $r['id'], verifierDroits: false), 201);
    }

    /** Écran « Retours en stock » : sorties dont du matériel peut encore revenir. */
    public function sortiesRetournables(Request $request, RetoursSortie $retours): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'recherche' => ['nullable', 'string', 'max:100'],
            'depuis' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json($retours->sortiesRetournables(Connecte::depuis($request), $f));
    }

    /** Derniers retours en stock (sorties rendues et retours de prêts). */
    public function derniersRetours(Request $request, RetoursSortie $retours): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid']]);

        return response()->json($retours->derniers(Connecte::depuis($request), $f));
    }
}
