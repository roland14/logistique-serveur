<?php

namespace App\Modules\Parc\Http\Controllers;

use App\Commun\Dates;
use App\Commun\Http\Pagination;
use App\Modules\Parc\Models\Chauffeur;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Parc\Services\Alertes;
use App\Modules\Parc\Services\Flotte;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/parc : véhicules, documents, chauffeurs, alertes. */
class FlotteController
{
    public function __construct(private readonly Flotte $flotte) {}

    private const TYPES = 'in:VL,PICKUP,CAMION,MOTO,ENGIN';

    public function vehicules(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'statut' => ['nullable', 'in:DISPONIBLE,EN_MISSION,EN_ENTRETIEN,IMMOBILISE,REFORME'],
            'type_vehicule' => ['nullable', self::TYPES], 'recherche' => ['nullable', 'string', 'max:60'], 'avec_reformes' => ['nullable', 'boolean']]);
        $f['avec_reformes'] = $request->boolean('avec_reformes');

        return Pagination::reponse($this->flotte->vehicules(Connecte::depuis($request), $f), $request, fn ($v) => Flotte::vehicule($v));
    }

    public function vehicule(Request $request, Vehicule $vehicule): JsonResponse
    {
        return response()->json($this->flotte->detailVehicule(Connecte::depuis($request), $vehicule));
    }

    public function creerVehicule(Request $request): JsonResponse
    {
        $d = $request->validate([
            'immatriculation' => ['required', 'string', 'max:20'], 'site_id' => ['required', 'uuid'],
            'marque' => ['required', 'string', 'max:60'], 'modele' => ['nullable', 'string', 'max:60'],
            'type_vehicule' => ['sometimes', self::TYPES], 'energie' => ['sometimes', 'in:DIESEL,ESSENCE'],
            'annee' => ['nullable', 'integer', 'min:1970', 'max:2100'], 'numero_chassis' => ['nullable', 'string', 'max:40'],
            'date_mise_service' => ['nullable', 'date_format:Y-m-d'], 'kilometrage' => ['sometimes', 'integer', 'min:0', 'max:5000000'],
            'capacite_reservoir' => ['nullable', 'numeric', 'gt:0', 'max:2000'], 'commentaire' => ['nullable', 'string', 'max:2000'],
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->flotte->detailVehicule($c, $this->flotte->creerVehicule($c, $d)), 201);
    }

    public function modifierVehicule(Request $request, Vehicule $vehicule): JsonResponse
    {
        $d = $request->validate([
            'immatriculation' => ['prohibited'], 'site_id' => ['sometimes', 'uuid'],
            'marque' => ['sometimes', 'string', 'max:60'], 'modele' => ['sometimes', 'nullable', 'string', 'max:60'],
            'type_vehicule' => ['sometimes', self::TYPES], 'energie' => ['sometimes', 'in:DIESEL,ESSENCE'],
            'annee' => ['sometimes', 'nullable', 'integer', 'min:1970', 'max:2100'], 'numero_chassis' => ['sometimes', 'nullable', 'string', 'max:40'],
            'date_mise_service' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'kilometrage' => ['sometimes', 'integer', 'min:0', 'max:5000000'],
            'capacite_reservoir' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:2000'], 'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'statut' => ['sometimes', 'in:DISPONIBLE,IMMOBILISE,REFORME'],
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->flotte->detailVehicule($c, $this->flotte->modifierVehicule($c, $vehicule, $d)));
    }

    public function ajouterDocument(Request $request, Vehicule $vehicule): JsonResponse
    {
        $d = $request->validate([
            'type_document' => ['required', 'in:ASSURANCE,VISITE_TECHNIQUE,CARTE_GRISE,VIGNETTE,AUTRE'],
            'numero' => ['nullable', 'string', 'max:60'], 'organisme' => ['nullable', 'string', 'max:150'],
            'date_debut' => ['nullable', 'date_format:Y-m-d'], 'date_expiration' => ['nullable', 'date_format:Y-m-d'],
            'cout' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
        ]);
        $doc = $this->flotte->ajouterDocument(Connecte::depuis($request), $vehicule, $d);

        return response()->json(Flotte::document($doc, Dates::aujourdhui()->toDateString()), 201);
    }

    public function chauffeurs(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'recherche' => ['nullable', 'string', 'max:100'], 'avec_inactifs' => ['nullable', 'boolean']]);
        $f['avec_inactifs'] = $request->boolean('avec_inactifs');

        return Pagination::reponse($this->flotte->chauffeurs(Connecte::depuis($request), $f), $request, fn ($ch) => Flotte::chauffeur($ch));
    }

    public function creerChauffeur(Request $request): JsonResponse
    {
        $d = $request->validate([
            'matricule' => ['required', 'string', 'max:20'], 'nom' => ['required', 'string', 'min:2', 'max:150'],
            'telephone' => ['nullable', 'string', 'max:40'], 'site_id' => ['required', 'uuid'],
            'numero_permis' => ['nullable', 'string', 'max:40'], 'categories_permis' => ['nullable', 'string', 'max:20'],
            'date_expiration_permis' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return response()->json(Flotte::chauffeur($this->flotte->creerChauffeur(Connecte::depuis($request), $d)), 201);
    }

    public function modifierChauffeur(Request $request, Chauffeur $chauffeur): JsonResponse
    {
        $d = $request->validate([
            'matricule' => ['prohibited'], 'nom' => ['sometimes', 'string', 'min:2', 'max:150'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'], 'site_id' => ['sometimes', 'uuid'],
            'numero_permis' => ['sometimes', 'nullable', 'string', 'max:40'], 'categories_permis' => ['sometimes', 'nullable', 'string', 'max:20'],
            'date_expiration_permis' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'actif' => ['sometimes', 'boolean'],
        ]);

        return response()->json(Flotte::chauffeur($this->flotte->modifierChauffeur(Connecte::depuis($request), $chauffeur, $d)));
    }

    /** ?site_id=&jours=30 */
    public function alertes(Request $request, Alertes $alertes): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'jours' => ['nullable', 'integer', 'min:0', 'max:365']]);

        return response()->json($alertes->tableau(Connecte::depuis($request), $f['site_id'] ?? null, (int) ($f['jours'] ?? 30)));
    }
}
