<?php

namespace App\Modules\Prets\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Prets\Services\DisponibiliteOutils;
use App\Modules\Prets\Services\FichePret;
use App\Modules\Prets\Services\Prets;
use App\Modules\Prets\Services\ReservationsOutils;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PretsController
{
    public function __construct(private readonly Prets $prets) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'site_id' => ['nullable', 'uuid'], 'statut' => ['nullable', 'in:EN_COURS,EN_RETARD,RENDU,ANNULE'],
            'type_pret' => ['nullable', 'in:PRET,AFFECTATION'], 'demandeur_id' => ['nullable', 'uuid'], 'article_id' => ['nullable', 'uuid'],
            'recherche' => ['nullable', 'string', 'max:100'],
        ]);

        return Pagination::reponse($this->prets->liste(Connecte::depuis($request), $f), $request, fn ($p) => Prets::versListe($p));
    }

    public function show(Request $request, string $pret): JsonResponse
    {
        return response()->json($this->prets->detail(Connecte::depuis($request), $pret));
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'site_id' => ['required', 'uuid'],
            'type_pret' => ['nullable', 'in:PRET,AFFECTATION'],
            'demandeur_id' => ['required', 'uuid'],
            'motif' => ['required', 'string', 'max:250'],
            'lieu' => ['nullable', 'string', 'max:200'],
            'projet' => ['nullable', 'string', 'max:150'],
            'date_pret' => ['nullable', 'date'],
            'retour_prevu' => ['nullable', 'date'],
            'commentaire' => ['nullable', 'string', 'max:1000'],
            'lignes' => ['required', 'array', 'min:1', 'max:100'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['nullable', 'numeric', 'gt:0'],
            'lignes.*.series' => ['nullable', 'array', 'max:500'],
            'lignes.*.series.*' => ['string', 'max:60'],
            'lignes.*.lot' => ['nullable', 'string', 'max:60'],
            'lignes.*.emplacement_id' => ['nullable', 'uuid'],
            'lignes.*.compteur' => ['nullable', 'numeric', 'min:0'],
            'ignorer_reservations' => ['nullable', 'boolean'],
        ]);

        return response()->json($this->prets->preter(Connecte::depuis($request), $d), 201);
    }

    public function rendre(Request $request, string $pret): JsonResponse
    {
        $d = $request->validate([
            'date_retour' => ['nullable', 'date'],
            'commentaire' => ['nullable', 'string', 'max:1000'],
            'emplacement_id' => ['nullable', 'uuid'],
            'lignes' => ['required', 'array', 'min:1', 'max:500'],
            'lignes.*.ligne_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['nullable', 'numeric', 'gt:0'],
            'lignes.*.etat' => ['required', 'in:BON,A_REVISER,EN_PANNE,PERDU'],
            'lignes.*.compteur' => ['nullable', 'numeric', 'min:0'],
            'lignes.*.remarque' => ['nullable', 'string', 'max:250'],
            'rendu_par_demandeur_id' => ['nullable', 'uuid'],
            'nouvelle_personne' => ['nullable', 'array'],
            'nouvelle_personne.nom' => ['required_with:nouvelle_personne', 'string', 'min:3', 'max:150'],
            'nouvelle_personne.matricule' => ['nullable', 'string', 'max:30'],
            'nouvelle_personne.fonction' => ['nullable', 'string', 'max:150'],
            'nouvelle_personne.telephone' => ['nullable', 'string', 'max:40'],
            'nouvelle_personne.direction_id' => ['required_with:nouvelle_personne', 'uuid'],
            'nouvelle_personne.departement_id' => ['required_with:nouvelle_personne', 'uuid'],
        ]);

        return response()->json($this->prets->rendre(Connecte::depuis($request), $pret, $d));
    }

    public function prolonger(Request $request, string $pret): JsonResponse
    {
        $d = $request->validate(['retour_prevu' => ['required', 'date'], 'commentaire' => ['nullable', 'string', 'max:250']]);
        $c = Connecte::depuis($request);
        $this->prets->prolonger($c, $pret, $d['retour_prevu'], $d['commentaire'] ?? null);

        return response()->json($this->prets->detail($c, $pret));
    }

    public function annuler(Request $request, string $pret): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:3', 'max:250']]);
        $c = Connecte::depuis($request);
        $this->prets->annuler($c, $pret, $d['motif']);

        return response()->json($this->prets->detail($c, $pret));
    }

    public function agent(Request $request, string $demandeur): JsonResponse
    {
        return response()->json($this->prets->agent(Connecte::depuis($request), $demandeur));
    }

    public function fiche(Request $request, FichePret $fiche, string $pret): Response
    {
        $doc = $fiche->rendre(Connecte::depuis($request), $pret);
        $disposition = $request->boolean('telecharger') ? 'attachment' : 'inline';

        return response($doc['contenu'], 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => "{$disposition}; filename=\"{$doc['nom']}\"", 'Cache-Control' => 'no-store']);
    }

    /** Où est cet outil : magasin, quarantaine, chez les agents, perdus ; appareils ; réservations à venir. */
    public function outil(Request $request, DisponibiliteOutils $dispo, string $article_outil): JsonResponse
    {
        return response()->json($dispo->article(Connecte::depuis($request), $article_outil));
    }

    public function reservations(Request $request, ReservationsOutils $reservations): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'article_id' => ['nullable', 'uuid'], 'demandeur_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:ACTIVE,HONOREE,ANNULEE,TOUTES']]);

        return response()->json($reservations->liste(Connecte::depuis($request), $f));
    }

    public function reservation(Request $request, ReservationsOutils $reservations, string $reservation): JsonResponse
    {
        return response()->json($reservations->detail(Connecte::depuis($request), $reservation));
    }

    public function reserver(Request $request, ReservationsOutils $reservations): JsonResponse
    {
        $d = $request->validate([
            'site_id' => ['required', 'uuid'], 'article_id' => ['required', 'uuid'], 'numero_serie' => ['nullable', 'string', 'max:60'],
            'quantite' => ['nullable', 'numeric', 'gt:0'], 'demandeur_id' => ['required', 'uuid'], 'du' => ['required', 'date'],
            'au' => ['nullable', 'date'], 'motif' => ['required', 'string', 'max:250'],
        ]);

        return response()->json($reservations->reserver(Connecte::depuis($request), $d), 201);
    }

    public function annulerReservation(Request $request, ReservationsOutils $reservations, string $reservation): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:3', 'max:250']]);

        return response()->json($reservations->annuler(Connecte::depuis($request), $reservation, $d['motif']));
    }
}
