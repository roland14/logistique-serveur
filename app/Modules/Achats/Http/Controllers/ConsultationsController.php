<?php

namespace App\Modules\Achats\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Catalogue\Services\Conditionnements;
use App\Modules\Achats\Services\Commandes;
use App\Modules\Achats\Services\Consultations;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/achats/consultations : demandes de devis, saisie des devis, comparaison, attribution. */
class ConsultationsController
{
    public function __construct(private readonly Consultations $consultations, private readonly Commandes $commandes) {}

    /** ?site_id=&statut=&recherche=&page=&taille= */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'site_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:OUVERTE,ATTRIBUEE,ANNULEE'],
            'recherche' => ['nullable', 'string', 'max:100'],
        ]);

        return Pagination::reponse($this->consultations->lister(Connecte::depuis($request), $f), $request, fn ($x) => Consultations::resume($x));
    }

    public function show(Request $request, string $consultation): JsonResponse
    {
        return response()->json($this->consultations->detail(Connecte::depuis($request), $consultation));
    }

    public function comparaison(Request $request, string $consultation): JsonResponse
    {
        return response()->json($this->consultations->comparaison(Connecte::depuis($request), $consultation));
    }

    /** Depuis une demande d'achat approuvée (demande_achat_id), ou avec site_id et lignes. */
    public function store(Request $request): JsonResponse
    {
        self::saisieParConditionnement($request);
        $d = $request->validate([
            'demande_achat_id' => ['sometimes', 'nullable', 'uuid'],
            'site_id' => ['required_without:demande_achat_id', 'nullable', 'uuid'],
            'objet' => ['required_without:demande_achat_id', 'nullable', 'string', 'min:3', 'max:250'],
            'date_limite' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lignes' => ['required_without:demande_achat_id', 'array', 'min:1', 'max:300'],
            'lignes.*.article_id' => ['required', 'uuid'],
            'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->consultations->detail($c, $this->consultations->ouvrir($c, $d)), 201);
    }

    /** Devis d'un fournisseur (le remplace s'il existe déjà). Lignes non citées : non proposées par ce fournisseur. */
    public function devis(Request $request, string $consultation): JsonResponse
    {
        $d = $request->validate([
            'fournisseur_id' => ['required', 'uuid'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:60'],
            'date_devis' => ['sometimes', 'date_format:Y-m-d'],
            'date_validite' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'delai_jours' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:730'],
            'devise' => ['sometimes', 'in:XAF,EUR,USD'],
            'conditions' => ['sometimes', 'nullable', 'string', 'max:500'],
            'lignes' => ['required', 'array', 'min:1', 'max:300'],
            'lignes.*.consultation_ligne_id' => ['required', 'uuid'],
            'lignes.*.prix_unitaire' => ['required', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,2'],
        ]);
        $c = Connecte::depuis($request);
        $this->consultations->enregistrerDevis($c, $consultation, $d);

        return response()->json($this->consultations->detail($c, $consultation), 201);
    }

    /** Le devis retenu devient un bon de commande. Réponse : le bon de commande créé, à valider. */
    public function attribuer(Request $request, string $consultation): JsonResponse
    {
        $d = $request->validate([
            'devis_id' => ['required', 'uuid'],
            'motif_choix' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->commandes->detail($c,
            $this->consultations->attribuer($c, $consultation, strtolower($d['devis_id']), $d['motif_choix'] ?? null)), 201);
    }

    public function annuler(Request $request, string $consultation): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:3', 'max:250']]);
        $c = Connecte::depuis($request);
        $this->consultations->annuler($c, $consultation, trim($d['motif']));

        return response()->json($this->consultations->detail($c, $consultation));
    }

    /** Lignes saisies par conditionnement (« conditionnement_id » et « nombre ») : quantité en unité de base. */
    private static function saisieParConditionnement(Request $request): void
    {
        if (is_array($lignes = $request->input('lignes'))) {
            $request->merge(['lignes' => Conditionnements::convertir($lignes)]);
        }
    }
}
