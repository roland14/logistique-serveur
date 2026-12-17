<?php

namespace App\Modules\Transport\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Transport\Services\Acheminement;
use App\Modules\Transport\Services\Expeditions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/transport/expeditions : préparation, départ, livraison, échec, replanification, annulation, suivi. */
class ExpeditionsController
{
    public function __construct(private readonly Expeditions $expeditions) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'statut' => ['nullable', 'in:PREPAREE,EN_ROUTE,LIVREE,ECHEC,ANNULEE'],
            'mission_id' => ['nullable', 'uuid'], 'type' => ['nullable', 'in:nivellement,livraison'], 'en_retard' => ['nullable', 'boolean'], 'recherche' => ['nullable', 'string', 'max:100']]);
        $f['en_retard'] = $request->boolean('en_retard');

        return Pagination::reponse($this->expeditions->lister(Connecte::depuis($request), $f), $request, fn ($e) => Expeditions::resume($e));
    }

    public function show(Request $request, string $expedition): JsonResponse
    {
        return response()->json($this->expeditions->detail(Connecte::depuis($request), $expedition));
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'site_id' => ['required', 'uuid'], 'type_destination' => ['required', 'in:SITE,CHANTIER,CLIENT,AUTRE'],
            'site_destination_id' => ['nullable', 'uuid', 'exists:App\Modules\Socle\Models\Site,id'], 'destination' => ['nullable', 'string', 'max:200'],
            'adresse' => ['nullable', 'string', 'max:250'], 'contact' => ['nullable', 'string', 'max:150'], 'telephone' => ['nullable', 'string', 'max:40'],
            'date_prevue' => ['required', 'date_format:Y-m-d'], 'nb_colis' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'poids_kg' => ['nullable', 'numeric', 'gt:0', 'max:99999999'], 'commentaire' => ['nullable', 'string', 'max:2000'],
            'piece_ids' => ['sometimes', 'array', 'max:200'], 'piece_ids.*' => ['uuid'],
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->expeditions->detail($c, $this->expeditions->creer($c, $d)), 201);
    }

    public function ajouterBons(Request $request, string $expedition): JsonResponse
    {
        $d = $request->validate(['piece_ids' => ['required', 'array', 'min:1', 'max:200'], 'piece_ids.*' => ['uuid']]);
        $c = Connecte::depuis($request);
        $this->expeditions->ajouterBons($c, $expedition, $d['piece_ids']);

        return response()->json($this->expeditions->detail($c, $expedition));
    }

    public function partir(Request $request, string $expedition): JsonResponse
    {
        // Nos véhicules : mission du parc ; prestataire (ROUTIER, AERIEN, AUTRE) : transporteur, n° de bordereau / LTA…
        $d = $request->validate(['mission_id' => ['nullable', 'required_without:mode_transport', 'uuid'], ...Acheminement::regles()]);
        $c = Connecte::depuis($request);
        $this->expeditions->partir($c, $expedition, $d);

        return response()->json($this->expeditions->detail($c, $expedition));
    }

    public function livrer(Request $request, string $expedition): JsonResponse
    {
        $d = $request->validate(['receptionnaire' => ['required', 'string', 'min:2', 'max:150'], 'observations' => ['nullable', 'string', 'max:2000']]);
        $c = Connecte::depuis($request);
        $this->expeditions->livrer($c, $expedition, $d);

        return response()->json($this->expeditions->detail($c, $expedition));
    }

    public function echec(Request $request, string $expedition): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:5', 'max:250']]);
        $c = Connecte::depuis($request);
        $this->expeditions->echec($c, $expedition, trim($d['motif']));

        return response()->json($this->expeditions->detail($c, $expedition));
    }

    public function replanifier(Request $request, string $expedition): JsonResponse
    {
        $d = $request->validate(['date_prevue' => ['required', 'date_format:Y-m-d']]);
        $c = Connecte::depuis($request);
        $this->expeditions->replanifier($c, $expedition, $d['date_prevue']);

        return response()->json($this->expeditions->detail($c, $expedition));
    }

    public function annuler(Request $request, string $expedition): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:5', 'max:250']]);
        $c = Connecte::depuis($request);
        $this->expeditions->annuler($c, $expedition, trim($d['motif']));

        return response()->json($this->expeditions->detail($c, $expedition));
    }
}
