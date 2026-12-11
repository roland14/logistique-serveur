<?php

namespace App\Modules\Transport\Http\Controllers;

use App\Commun\Dates;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Services\Transferts;
use App\Modules\Transport\Http\Requests\NivellementRequest;
use App\Modules\Transport\Services\Expeditions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * POST /v1/transport/nivellements : rééquilibrage du stock entre magasins.
 * Crée le transfert (bon de transfert, stock en route) et, dans la même transaction, l'expédition qui le transporte.
 * Le site d'arrivée réceptionne ensuite le transfert comme d'habitude.
 */
class NivellementsController
{
    public function __construct(private readonly Transferts $transferts, private readonly Expeditions $expeditions) {}

    public function store(NivellementRequest $request): JsonResponse
    {
        $c = Connecte::depuis($request);
        $d = $request->validated();
        $aujourdhui = Dates::aujourdhui()->toDateString();

        [$transfertId, $expeditionId] = DB::transaction(function () use ($c, $d, $aujourdhui) {
            $t = $this->transferts->expedier($c, $d);
            $expeditionId = $this->expeditions->creer($c, [
                'site_id' => $d['site_depart_id'], 'type_destination' => 'SITE', 'site_destination_id' => $d['site_arrivee_id'],
                'date_prevue' => max($d['date_prevue'] ?? $aujourdhui, $aujourdhui),
                'nb_colis' => $d['nb_colis'] ?? null, 'poids_kg' => $d['poids_kg'] ?? null,
                'contact' => $d['contact'] ?? null, 'telephone' => $d['telephone'] ?? null,
                'commentaire' => $d['commentaire'] ?? null, 'piece_ids' => [$t->piece_expedition_id],
            ]);

            return [$t->id, $expeditionId];
        });

        return response()->json([...$this->expeditions->detail($c, $expeditionId), 'transfert_id' => $transfertId], 201);
    }
}
