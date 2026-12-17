<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Http\Requests\AnnulationRequest;
use App\Modules\Stock\Http\Requests\ExpeditionRequest;
use App\Modules\Stock\Http\Requests\ReceptionRequest;
use App\Modules\Stock\Services\Transferts;
use App\Modules\Transport\Services\Acheminement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/stock/transferts : expédition, réception, annulation, liste et détail. */
class TransfertsController
{
    public function __construct(private readonly Transferts $transferts) {}

    /** ?statut=EN_TRANSIT|RECU|RECU_AVEC_ECART|ANNULE&site_id=&sens=entrant|sortant&page=&taille= */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'statut' => ['nullable', 'in:EN_TRANSIT,RECU,RECU_AVEC_ECART,ANNULE'],
            'site_id' => ['nullable', 'uuid'],
            'sens' => ['nullable', 'in:entrant,sortant'],
            'mode_transport' => ['nullable', 'in:INTERNE,ROUTIER,AERIEN,AUTRE,EXTERNE'],
            'recherche' => ['nullable', 'string', 'max:100'],
        ]);

        return Pagination::reponse($this->transferts->lister(Connecte::depuis($request), $f), $request,
            fn ($t) => Transferts::resume($t));
    }

    /** ?mode_transport=ROUTIER|AERIEN|AUTRE&recherche= : transporteurs déjà utilisés, les plus fréquents d'abord. */
    public function transporteurs(Request $request): JsonResponse
    {
        $f = $request->validate(['mode_transport' => ['nullable', 'in:INTERNE,ROUTIER,AERIEN,AUTRE'], 'recherche' => ['nullable', 'string', 'max:100']]);

        return response()->json(Acheminement::transporteurs($f['mode_transport'] ?? null, $f['recherche'] ?? null));
    }

    public function show(Request $request, string $transfert): JsonResponse
    {
        return response()->json($this->transferts->detail(Connecte::depuis($request), $transfert));
    }

    public function store(ExpeditionRequest $request): JsonResponse
    {
        $c = Connecte::depuis($request);
        $t = $this->transferts->expedier($c, $request->validated());

        return response()->json($this->transferts->detail($c, $t->id, verifierDroits: false), 201);
    }

    public function reception(ReceptionRequest $request, string $transfert): JsonResponse
    {
        $c = Connecte::depuis($request);
        $t = $this->transferts->receptionner($c, $transfert, $request->validated());

        return response()->json($this->transferts->detail($c, $t->id, verifierDroits: false));
    }

    public function annuler(AnnulationRequest $request, string $transfert): JsonResponse
    {
        $c = Connecte::depuis($request);
        $t = $this->transferts->annuler($c, $transfert, trim($request->validated('motif')));

        return response()->json($this->transferts->detail($c, $t->id, verifierDroits: false));
    }
}
