<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Http\Requests\AnnulationRequest;
use App\Modules\Stock\Http\Requests\ComptageRequest;
use App\Modules\Stock\Http\Requests\InventaireRequest;
use App\Modules\Stock\Http\Requests\LigneTrouveeRequest;
use App\Modules\Stock\Services\Inventaires;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/stock/inventaires : ouverture, comptage, ligne trouvée, validation, annulation, liste et détail. */
class InventairesController
{
    public function __construct(private readonly Inventaires $inventaires) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'statut' => ['nullable', 'in:EN_COURS,VALIDE,ANNULE']]);

        return Pagination::reponse($this->inventaires->lister(Connecte::depuis($request), $f), $request,
            fn ($i) => Inventaires::resume($i));
    }

    public function show(Request $request, string $inventaire): JsonResponse
    {
        return response()->json($this->inventaires->detail(Connecte::depuis($request), $inventaire));
    }

    public function store(InventaireRequest $request): JsonResponse
    {
        $c = Connecte::depuis($request);
        $inv = $this->inventaires->ouvrir($c, $request->validated());

        return response()->json($this->inventaires->detail($c, $inv->id), 201);
    }

    public function compter(ComptageRequest $request, string $inventaire): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->inventaires->compter($c, $inventaire, $request->validated());

        return response()->json($this->inventaires->detail($c, $inventaire));
    }

    public function ajouterLigne(LigneTrouveeRequest $request, string $inventaire): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->inventaires->ajouterLigne($c, $inventaire, $request->validated());

        return response()->json($this->inventaires->detail($c, $inventaire), 201);
    }

    public function valider(Request $request, string $inventaire): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->inventaires->valider($c, $inventaire);

        return response()->json($this->inventaires->detail($c, $inventaire));
    }

    public function annuler(AnnulationRequest $request, string $inventaire): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->inventaires->annuler($c, $inventaire, trim($request->validated('motif')));

        return response()->json($this->inventaires->detail($c, $inventaire));
    }
}
