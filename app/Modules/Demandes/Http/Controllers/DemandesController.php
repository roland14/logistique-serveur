<?php

namespace App\Modules\Demandes\Http\Controllers;

use App\Modules\Demandes\Services\Rattachement;
use Illuminate\Support\Facades\DB;
use App\Commun\Http\Pagination;
use App\Modules\Demandes\Http\Requests\ApprobationRequest;
use App\Modules\Demandes\Http\Requests\DemandeRequest;
use App\Modules\Demandes\Http\Requests\ServiceRequest;
use App\Modules\Demandes\Services\Demandes;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Http\Requests\AnnulationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/demandes : saisie, approbation, rejet, service, clôture du reliquat, annulation, liste et détail. */
class DemandesController
{
    public function __construct(private readonly Demandes $demandes) {}

    /** ?site_id=&direction_id=&statut=&priorite=&a_servir=1&miennes=1&recherche=&page=&taille= */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'site_id' => ['nullable', 'uuid'],
            'direction_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:SOUMISE,APPROUVEE,REJETEE,CLOTUREE,ANNULEE'],
            'priorite' => ['nullable', 'in:NORMALE,URGENTE'],
            'a_servir' => ['nullable', 'boolean'],
            'recherche' => ['nullable', 'string', 'max:100'],
            'miennes' => ['nullable', 'boolean'],
        ]);
        $f['a_servir'] = $request->boolean('a_servir');
        $f['miennes'] = $request->boolean('miennes');

        return Pagination::reponse($this->demandes->lister(Connecte::depuis($request), $f), $request, fn ($d) => Demandes::resume($d));
    }

    public function show(Request $request, string $demande): JsonResponse
    {
        return response()->json($this->demandes->detail(Connecte::depuis($request), $demande));
    }

    public function store(DemandeRequest $request): JsonResponse
    {
        $c = Connecte::depuis($request);
        $donnees = $request->validated();
        $rattachement = Rattachement::preparer($donnees);
        $d = DB::transaction(function () use ($c, $donnees, $rattachement) {
            $d = $this->demandes->saisir($c, $donnees);
            DB::table('demandes.demandes')->where('id', $d->id)->update($rattachement);

            return $d;
        });

        return response()->json($this->demandes->detail($c, $d->id), 201);
    }

    public function approuver(ApprobationRequest $request, string $demande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->demandes->approuver($c, $demande, $request->validated());

        return response()->json($this->demandes->detail($c, $demande));
    }

    public function rejeter(AnnulationRequest $request, string $demande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->demandes->rejeter($c, $demande, trim($request->validated('motif')));

        return response()->json($this->demandes->detail($c, $demande));
    }

    public function servir(ServiceRequest $request, string $demande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $resultat = $this->demandes->servir($c, $demande, $request->validated());

        return response()->json([...$this->demandes->detail($c, $demande), 'bon_sortie' => $resultat['bon_sortie'],
            'bon_sortie_id' => $resultat['piece_id']], 201);
    }

    public function cloturer(AnnulationRequest $request, string $demande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->demandes->cloturer($c, $demande, trim($request->validated('motif')));

        return response()->json($this->demandes->detail($c, $demande));
    }

    public function annuler(AnnulationRequest $request, string $demande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->demandes->annuler($c, $demande, trim($request->validated('motif')));

        return response()->json($this->demandes->detail($c, $demande));
    }
}
