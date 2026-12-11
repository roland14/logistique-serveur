<?php

namespace App\Modules\Achats\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Catalogue\Services\Conditionnements;
use App\Modules\Achats\Services\Retours;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/achats/retours : retours fournisseur et leur règlement. */
class RetoursController
{
    public function __construct(private readonly Retours $retours) {}

    private const LIGNES = [
        'lignes' => ['required', 'array', 'min:1', 'max:500'],
        'lignes.*.article_id' => ['required', 'uuid'],
        'lignes.*.quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
        'lignes.*.emplacement_id' => ['sometimes', 'nullable', 'uuid'],
        'lignes.*.lot' => ['sometimes', 'nullable', 'string', 'max:60'],
        'lignes.*.date_peremption' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        'lignes.*.series' => ['sometimes', 'array', 'max:1000'],
        'lignes.*.series.*' => ['string', 'max:80'],
    ];

    /** ?site_id=&fournisseur_id=&statut=EN_ATTENTE|REGLE&page=&taille= */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'site_id' => ['nullable', 'uuid'],
            'fournisseur_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:EN_ATTENTE,REGLE'],
        ]);

        return Pagination::reponse($this->retours->lister(Connecte::depuis($request), $f), $request, fn ($r) => Retours::resume($r));
    }

    public function show(Request $request, string $retour): JsonResponse
    {
        return response()->json($this->retours->detail(Connecte::depuis($request), $retour));
    }

    public function store(Request $request): JsonResponse
    {
        self::saisieParConditionnement($request);
        $d = $request->validate([
            'site_id' => ['required', 'uuid'],
            'fournisseur_id' => ['required', 'uuid'],
            'commande_id' => ['sometimes', 'nullable', 'uuid'],
            'motif' => ['required', 'in:'.implode(',', array_keys(Retours::MOTIFS))],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'date_retour' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ignorer_reservations' => ['sometimes', 'boolean'],
            'forcer_garantie' => ['sometimes', 'boolean'],
            ...self::LIGNES,
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->retours->detail($c, $this->retours->creer($c, $d)), 201);
    }

    /** Avoir reçu (référence obligatoire, montant conseillé) ou retour sans suite. */
    public function regler(Request $request, string $retour): JsonResponse
    {
        $d = $request->validate([
            'reglement' => ['required', 'in:AVOIR,SANS_SUITE'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:60'],
            'montant' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,2'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $c = Connecte::depuis($request);
        $this->retours->regler($c, $retour, $d);

        return response()->json($this->retours->detail($c, $retour));
    }

    /** Remplacement ou réparation : le matériel revient (bon d'entrée au coût de départ). */
    public function recevoir(Request $request, string $retour): JsonResponse
    {
        self::saisieParConditionnement($request);
        $d = $request->validate([
            'reglement' => ['required', 'in:REMPLACEMENT,REPARATION'],
            'numero_bl' => ['sometimes', 'nullable', 'string', 'max:60'],
            'date_reception' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:500'],
            ...self::LIGNES,
        ]);
        $c = Connecte::depuis($request);
        $this->retours->recevoir($c, $retour, $d);

        return response()->json($this->retours->detail($c, $retour), 201);
    }

    /** Lignes saisies par conditionnement (« conditionnement_id » et « nombre ») : quantité en unité de base. */
    private static function saisieParConditionnement(Request $request): void
    {
        if (is_array($lignes = $request->input('lignes'))) {
            $request->merge(['lignes' => Conditionnements::convertir($lignes)]);
        }
    }
}
