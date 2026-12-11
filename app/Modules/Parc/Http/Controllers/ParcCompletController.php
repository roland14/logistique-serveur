<?php

namespace App\Modules\Parc\Http\Controllers;

use App\Modules\Imports\Services\Lecteur;
use App\Modules\Parc\Services\Cartes;
use App\Modules\Parc\Services\Pneus;
use App\Modules\Parc\Services\ReservationsVehicules;
use App\Modules\Parc\Services\Sinistres;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/parc : cartes carburant, sinistres, pneus, réservations des véhicules de pool. */
class ParcCompletController
{
    public function __construct(
        private readonly Cartes $cartes,
        private readonly Sinistres $sinistres,
        private readonly Pneus $pneus,
        private readonly ReservationsVehicules $reservations,
    ) {}

    // ------------------------------------------------------------------ cartes carburant

    /** ?site_id=&vehicule_id=&statut= */
    public function cartes(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'vehicule_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:ACTIVE,BLOQUEE,RESILIEE']]);

        return response()->json($this->cartes->lister(Connecte::depuis($request), $f));
    }

    public function creerCarte(Request $request): JsonResponse
    {
        $d = $request->validate([
            // Émetteur : un fournisseur (fournisseur_id) ; « emetteur » en texte reste accepté pour les anciens appels
            'numero' => ['required', 'string', 'max:40'], 'fournisseur_id' => ['required_without:emetteur', 'nullable', 'uuid'],
            'emetteur' => ['required_without:fournisseur_id', 'nullable', 'string', 'max:80'], 'site_id' => ['required', 'uuid'],
            'vehicule_id' => ['nullable', 'uuid'], 'plafond_mensuel' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'date_expiration' => ['nullable', 'date_format:Y-m-d'], 'commentaire' => ['nullable', 'string', 'max:250'],
        ]);
        $c = Connecte::depuis($request);
        $id = $this->cartes->creer($c, $d);

        return response()->json(collect($this->cartes->lister($c, []))->firstWhere('id', $id), 201);
    }

    public function modifierCarte(Request $request, string $carte): JsonResponse
    {
        $d = $request->validate([
            'vehicule_id' => ['sometimes', 'nullable', 'uuid'], 'plafond_mensuel' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'date_expiration' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'statut' => ['sometimes', 'in:ACTIVE,BLOQUEE,RESILIEE'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:250'], 'fournisseur_id' => ['sometimes', 'uuid'],
        ]);
        $c = Connecte::depuis($request);
        $this->cartes->modifier($c, $carte, $d);

        return response()->json(collect($this->cartes->lister($c, []))->firstWhere('id', $carte));
    }

    /**
     * Relevé du pétrolier : « transactions » en JSON ([date, montant, litres, station, reference]),
     * ou « fichier » Excel / CSV avec ces colonnes.
     */
    public function releve(Request $request, string $carte): JsonResponse
    {
        if ($request->hasFile('fichier')) {
            $request->validate(['fichier' => ['file', 'max:5120']]);
            $f = $request->file('fichier');
            [, $lignes] = Lecteur::lire($f->getRealPath(), $f->getClientOriginalName());
            $transactions = array_values(array_map(fn ($l) => [
                'date' => Lecteur::date($l['date'] ?? $l['date_transaction'] ?? ''),
                'montant' => Lecteur::nombre($l['montant'] ?? ''), 'litres' => Lecteur::nombre($l['litres'] ?? $l['quantite'] ?? ''),
                'station' => $l['station'] ?? null, 'reference' => $l['reference'] ?? $l['numero'] ?? $l['transaction'] ?? '',
            ], $lignes));
            $request->merge(['transactions' => $transactions]);
        }
        $d = $request->validate([
            'transactions' => ['required', 'array', 'min:1', 'max:2000'],
            'transactions.*.date' => ['required', 'date_format:Y-m-d'],
            'transactions.*.montant' => ['required', 'numeric', 'min:0'],
            'transactions.*.litres' => ['nullable', 'numeric', 'min:0'],
            'transactions.*.station' => ['nullable', 'string', 'max:150'],
            'transactions.*.reference' => ['required', 'string', 'max:60'],
        ]);

        return response()->json($this->cartes->importerReleve(Connecte::depuis($request), $carte, $d['transactions']), 201);
    }

    /** ?du=&au= (par défaut : le mois en cours) */
    public function rapprochement(Request $request, string $carte): JsonResponse
    {
        $d = $request->validate(['du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:du']]);
        $debut = $d['du'] ?? now('Africa/Brazzaville')->startOfMonth()->toDateString();
        $fin = $d['au'] ?? now('Africa/Brazzaville')->endOfMonth()->toDateString();

        return response()->json($this->cartes->rapprochement(Connecte::depuis($request), $carte, $debut, $fin));
    }

    // ------------------------------------------------------------------ sinistres

    /** ?site_id=&vehicule_id=&statut=&ouverts=1 */
    public function sinistres(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'vehicule_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:DECLARE,EN_EXPERTISE,EN_REPARATION,CLOS'], 'ouverts' => ['nullable', 'boolean']]);
        $f['ouverts'] = $request->boolean('ouverts');

        return response()->json($this->sinistres->lister(Connecte::depuis($request), $f));
    }

    public function sinistre(Request $request, string $sinistre): JsonResponse
    {
        return response()->json($this->sinistres->detail(Connecte::depuis($request), $sinistre));
    }

    public function declarerSinistre(Request $request): JsonResponse
    {
        $d = $request->validate([
            'vehicule_id' => ['required', 'uuid'], 'chauffeur_id' => ['nullable', 'uuid'], 'mission_id' => ['nullable', 'uuid'],
            'type_sinistre' => ['required', 'in:'.implode(',', array_keys(Sinistres::TYPES))], 'survenu_le' => ['required', 'date'],
            'lieu' => ['required', 'string', 'min:2', 'max:200'], 'description' => ['required', 'string', 'min:5', 'max:4000'],
            'blesses' => ['sometimes', 'boolean'], 'tiers_implique' => ['sometimes', 'boolean'], 'tiers' => ['nullable', 'string', 'max:500'],
            'constat_amiable' => ['sometimes', 'boolean'], 'rapport_police' => ['nullable', 'string', 'max:60'],
            'responsabilite' => ['sometimes', 'in:INCONNUE,NOTRE,TIERS,PARTAGEE'], 'immobilise' => ['sometimes', 'boolean'],
            'montant_estime' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->sinistres->detail($c, $this->sinistres->declarer($c, $d)), 201);
    }

    public function suivreSinistre(Request $request, string $sinistre): JsonResponse
    {
        $d = $request->validate([
            'statut' => ['sometimes', 'in:DECLARE,EN_EXPERTISE,EN_REPARATION'], 'responsabilite' => ['sometimes', 'in:INCONNUE,NOTRE,TIERS,PARTAGEE'],
            'declare_assurance_le' => ['sometimes', 'nullable', 'date_format:Y-m-d'], 'dossier_assurance' => ['sometimes', 'nullable', 'string', 'max:60'],
            'montant_estime' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'franchise' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'rapport_police' => ['sometimes', 'nullable', 'string', 'max:60'], 'constat_amiable' => ['sometimes', 'boolean'],
            'tiers_implique' => ['sometimes', 'boolean'], 'tiers' => ['sometimes', 'nullable', 'string', 'max:500'],
            'blesses' => ['sometimes', 'boolean'], 'entretien_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $c = Connecte::depuis($request);
        $this->sinistres->suivre($c, $sinistre, $d);

        return response()->json($this->sinistres->detail($c, $sinistre));
    }

    public function cloreSinistre(Request $request, string $sinistre): JsonResponse
    {
        $d = $request->validate([
            'conclusion' => ['required', 'string', 'min:5', 'max:500'], 'montant_indemnise' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'responsabilite' => ['sometimes', 'in:INCONNUE,NOTRE,TIERS,PARTAGEE'], 'reformer' => ['sometimes', 'boolean'],
        ]);
        $c = Connecte::depuis($request);
        $this->sinistres->clore($c, $sinistre, $d);

        return response()->json($this->sinistres->detail($c, $sinistre));
    }

    // ------------------------------------------------------------------ pneus

    /** ?site_id=&vehicule_id=&statut=&dimension= */
    public function pneus(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'vehicule_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:EN_STOCK,MONTE,REFORME'], 'dimension' => ['nullable', 'string', 'max:30']]);

        return response()->json($this->pneus->lister(Connecte::depuis($request), $f));
    }

    public function pneusDuVehicule(Request $request, string $vehicule): JsonResponse
    {
        return response()->json($this->pneus->duVehicule(Connecte::depuis($request), $vehicule));
    }

    public function creerPneu(Request $request): JsonResponse
    {
        $d = $request->validate([
            'numero' => ['required', 'string', 'max:40'], 'marque' => ['required', 'string', 'max:60'], 'dimension' => ['required', 'string', 'max:30'],
            'site_id' => ['required', 'uuid'], 'date_achat' => ['nullable', 'date_format:Y-m-d'], 'cout' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'fournisseur_id' => ['required', 'uuid'],                       // fournisseur du pneu (Achats → Fournisseurs)
        ]);
        $c = Connecte::depuis($request);
        $id = $this->pneus->creer($c, $d);

        return response()->json(collect($this->pneus->lister($c, ['site_id' => $d['site_id']]))->firstWhere('id', $id), 201);
    }

    public function monterPneu(Request $request, string $pneu): JsonResponse
    {
        $d = $request->validate(['vehicule_id' => ['required', 'uuid'], 'position' => ['required', 'in:'.implode(',', Pneus::POSITIONS)],
            'kilometrage' => ['nullable', 'integer', 'min:0', 'max:5000000'], 'profondeur_mm' => ['nullable', 'numeric', 'min:0', 'max:40']]);
        $c = Connecte::depuis($request);
        $this->pneus->monter($c, $pneu, $d);

        return response()->json($this->pneus->duVehicule($c, $d['vehicule_id']));
    }

    public function demonterPneu(Request $request, string $pneu): JsonResponse
    {
        $d = $request->validate(['kilometrage' => ['nullable', 'integer', 'min:0', 'max:5000000'], 'profondeur_mm' => ['nullable', 'numeric', 'min:0', 'max:40'],
            'motif' => ['nullable', 'string', 'max:250'], 'reformer' => ['sometimes', 'boolean']]);
        $this->pneus->demonter(Connecte::depuis($request), $pneu, $d);

        return response()->json(['statut' => 'ok']);
    }

    public function reformerPneu(Request $request, string $pneu): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:3', 'max:250']]);
        $this->pneus->reformer(Connecte::depuis($request), $pneu, trim($d['motif']));

        return response()->json(['statut' => 'ok']);
    }

    // ------------------------------------------------------------------ réservations de véhicules

    /** ?site_id=&du=&au=&statut=&vehicule_id=&miennes=1 */
    public function reservations(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d'],
            'statut' => ['nullable', 'in:DEMANDEE,CONFIRMEE,REFUSEE,ANNULEE,UTILISEE'], 'vehicule_id' => ['nullable', 'uuid'], 'miennes' => ['nullable', 'boolean']]);
        $f['miennes'] = $request->boolean('miennes');

        return response()->json($this->reservations->lister(Connecte::depuis($request), $f));
    }

    /** ?site_id=&debut=&fin=&type_vehicule= */
    public function disponibles(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['required', 'uuid'], 'debut' => ['required', 'date'], 'fin' => ['required', 'date'],
            'type_vehicule' => ['nullable', 'string', 'max:12']]);

        return response()->json($this->reservations->disponibles(Connecte::depuis($request), $d['site_id'], $d['debut'], $d['fin'],
            $d['type_vehicule'] ?? null));
    }

    public function demanderReservation(Request $request): JsonResponse
    {
        $d = $request->validate([
            'site_id' => ['required', 'uuid'], 'motif' => ['required', 'string', 'min:3', 'max:250'], 'destination' => ['required', 'string', 'max:150'],
            'debut' => ['required', 'date'], 'fin' => ['required', 'date'], 'passagers' => ['nullable', 'integer', 'min:1', 'max:60'],
            'avec_chauffeur' => ['sometimes', 'boolean'], 'type_vehicule' => ['nullable', 'string', 'max:12'],
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->reservation($c, $this->reservations->demander($c, $d)), 201);
    }

    public function confirmerReservation(Request $request, string $reservation): JsonResponse
    {
        $d = $request->validate(['vehicule_id' => ['required', 'uuid'], 'chauffeur_id' => ['nullable', 'uuid']]);
        $c = Connecte::depuis($request);
        $this->reservations->confirmer($c, $reservation, $d);

        return response()->json($this->reservation($c, $reservation));
    }

    public function refuserReservation(Request $request, string $reservation): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:3', 'max:250']]);
        $c = Connecte::depuis($request);
        $this->reservations->refuser($c, $reservation, trim($d['motif']));

        return response()->json($this->reservation($c, $reservation));
    }

    public function annulerReservation(Request $request, string $reservation): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->reservations->annuler($c, $reservation);

        return response()->json($this->reservation($c, $reservation));
    }

    public function demarrerReservation(Request $request, string $reservation): JsonResponse
    {
        $d = $request->validate(['chauffeur_id' => ['nullable', 'uuid'], 'km_depart' => ['nullable', 'integer', 'min:0', 'max:5000000']]);
        $c = Connecte::depuis($request);
        $this->reservations->demarrer($c, $reservation, $d);

        return response()->json($this->reservation($c, $reservation), 201);
    }

    private function reservation(Connecte $c, string $id): ?array
    {
        $r = \Illuminate\Support\Facades\DB::table('parc.reservations')->where('id', $id)->first(['debut', 'site_id']);

        return collect($this->reservations->lister($c, ['site_id' => $r->site_id]))->firstWhere('id', $id)
            ?? collect($this->reservations->lister($c, ['miennes' => true]))->firstWhere('id', $id);
    }
}
