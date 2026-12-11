<?php

namespace App\Modules\Achats\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Catalogue\Services\Conditionnements;
use App\Modules\Achats\Services\Commandes;
use App\Modules\Achats\Services\DemandesAchat;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/achats/demandes-achat : saisie, approbation ou rejet, annulation, passage en bon de commande. */
class DemandesAchatController
{
    public function __construct(private readonly DemandesAchat $demandes, private readonly Commandes $commandes) {}

    /** ?site_id=&statut=&recherche=&page=&taille= */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'site_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:SOUMISE,APPROUVEE,REJETEE,COMMANDEE,ANNULEE'],
            'recherche' => ['nullable', 'string', 'max:100'],
        ]);

        return Pagination::reponse($this->demandes->lister(Connecte::depuis($request), $f), $request, fn ($d) => DemandesAchat::resume($d));
    }

    public function show(Request $request, string $demande): JsonResponse
    {
        return response()->json($this->demandes->detail(Connecte::depuis($request), $demande));
    }

    public function store(Request $request): JsonResponse
    {
        self::saisieParConditionnement($request);
        $d = $request->validate([
            'site_id' => ['required', 'uuid'],
            'direction_id' => ['sometimes', 'nullable', 'uuid'],
            'objet' => ['required', 'string', 'min:3', 'max:250'],
            'justification' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'priorite' => ['sometimes', 'in:NORMALE,URGENTE'],
            'date_besoin' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lignes' => ['required', 'array', 'min:1', 'max:300'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.prix_estime' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,2'],
            'lignes.*.commentaire' => ['sometimes', 'nullable', 'string', 'max:250'],
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->demandes->detail($c, $this->demandes->saisir($c, $d)), 201);
    }

    public function update(Request $request, string $demande): JsonResponse
    {
        self::saisieParConditionnement($request);
        $d = $request->validate([
            'direction_id' => ['sometimes', 'nullable', 'uuid'],
            'objet' => ['sometimes', 'string', 'min:3', 'max:250'],
            'justification' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'priorite' => ['sometimes', 'in:NORMALE,URGENTE'],
            'date_besoin' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lignes' => ['sometimes', 'array', 'min:1', 'max:300'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'lignes.*.prix_estime' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,2'],
            'lignes.*.commentaire' => ['sometimes', 'nullable', 'string', 'max:250'],
        ]);
        $c = Connecte::depuis($request);
        $this->demandes->modifier($c, $demande, $d);

        return response()->json($this->demandes->detail($c, $demande));
    }

    public function approuver(Request $request, string $demande): JsonResponse
    {
        $d = $request->validate(['commentaire' => ['sometimes', 'nullable', 'string', 'max:250']]);
        $c = Connecte::depuis($request);
        $this->demandes->approuver($c, $demande, $d['commentaire'] ?? null);

        return response()->json($this->demandes->detail($c, $demande));
    }

    public function rejeter(Request $request, string $demande): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:3', 'max:250']]);
        $c = Connecte::depuis($request);
        $this->demandes->rejeter($c, $demande, trim($d['motif']));

        return response()->json($this->demandes->detail($c, $demande));
    }

    public function annuler(Request $request, string $demande): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:3', 'max:250']]);
        $c = Connecte::depuis($request);
        $this->demandes->annuler($c, $demande, trim($d['motif']));

        return response()->json($this->demandes->detail($c, $demande));
    }

    /** Bon de commande direct (sans consultation). Réponse : le bon de commande créé, à valider. */
    public function commander(Request $request, string $demande): JsonResponse
    {
        $d = $request->validate([
            'fournisseur_id' => ['required', 'uuid'],
            'devise' => ['sometimes', 'in:XAF,EUR,USD'],
            'date_livraison_prevue' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'reference_fournisseur' => ['sometimes', 'nullable', 'string', 'max:60'],
            'prix' => ['sometimes', 'array', 'max:300'],
            'prix.*.da_ligne_id' => ['required', 'uuid'],
            'prix.*.prix_unitaire' => ['required', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,2'],
            'externe' => ['sometimes', 'boolean'],
            'numero_achats' => ['required_if_accepted:externe', 'nullable', 'string', 'max:60'],
            'date_commande' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        $c = Connecte::depuis($request);
        $commandeId = $this->demandes->commander($c, $demande, $d);
        $liens = ($d['externe'] ?? false) ? \App\Modules\Achats\Services\ArticlesFournisseurs::lierCommande($commandeId) : 0;

        return response()->json([...$this->commandes->detail($c, $commandeId), 'liens_crees' => $liens], 201);
    }

    /** Lignes saisies par conditionnement (« conditionnement_id » et « nombre ») : quantité en unité de base. */
    private static function saisieParConditionnement(Request $request): void
    {
        if (is_array($lignes = $request->input('lignes'))) {
            $request->merge(['lignes' => Conditionnements::convertir($lignes)]);
        }
    }
}
