<?php

namespace App\Modules\Equipements\Http\Controllers;

use App\Modules\Equipements\Services\Contrats;
use App\Modules\Equipements\Services\Garanties;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/equipements/garanties et /v1/equipements/contrats */
class GarantiesContratsController
{
    public function __construct(private readonly Garanties $garanties, private readonly Contrats $contrats) {}

    // ------------------------------------------------------------------ garanties

    /** ?statut=EN_COURS|BIENTOT|EXPIREE&article_id=&fournisseur_id=&en_service=1 */
    public function garanties(Request $request): JsonResponse
    {
        $f = $request->validate(['statut' => ['nullable', 'in:EN_COURS,BIENTOT,EXPIREE'], 'article_id' => ['nullable', 'uuid'],
            'fournisseur_id' => ['nullable', 'uuid'], 'en_service' => ['nullable', 'boolean']]);
        $f['en_service'] = $request->boolean('en_service');

        return response()->json($this->garanties->lister(Connecte::depuis($request), $f));
    }

    /** ?article_id=&numero= : l'appareil est-il sous garantie ? */
    public function etat(Request $request): JsonResponse
    {
        $f = $request->validate(['article_id' => ['required', 'uuid'], 'numero' => ['required', 'string', 'max:80']]);

        return response()->json(Garanties::etat($f['article_id'], $f['numero']));
    }

    public function ajouter(Request $request): JsonResponse
    {
        $d = $request->validate([
            'article_id' => ['required', 'uuid'], 'numero_serie' => ['required', 'string', 'max:80'],
            'type_garantie' => ['required', 'in:CONSTRUCTEUR,FOURNISSEUR,EXTENSION'], 'date_debut' => ['required', 'date_format:Y-m-d'],
            'date_fin' => ['required', 'date_format:Y-m-d'], 'fournisseur_id' => ['nullable', 'uuid'],
            'reference' => ['nullable', 'string', 'max:60'], 'conditions' => ['nullable', 'string', 'max:500'],
        ]);
        $this->garanties->ajouter(Connecte::depuis($request), $d);

        return response()->json(Garanties::etat($d['article_id'], $d['numero_serie']), 201);
    }

    public function annuler(Request $request, string $garantie): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:3', 'max:250']]);
        $this->garanties->annuler(Connecte::depuis($request), $garantie, trim($d['motif']));

        return response()->json(['statut' => 'ok']);
    }

    /** Durée de garantie d'un article (mois) ; null pour ne plus ouvrir de garantie automatique. */
    public function duree(Request $request, string $article): JsonResponse
    {
        $d = $request->validate(['mois' => ['present', 'nullable', 'integer', 'min:1', 'max:240'], 'conditions' => ['nullable', 'string', 'max:500']]);
        $this->garanties->definirDuree(Connecte::depuis($request), $article, $d['mois'], $d['conditions'] ?? null);

        return response()->json(['article_id' => $article, 'mois' => $d['mois']]);
    }

    // ------------------------------------------------------------------ contrats

    /** ?site_id=&fournisseur_id=&type_contrat=&statut=&a_traiter=1 */
    public function contrats(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'fournisseur_id' => ['nullable', 'uuid'],
            'type_contrat' => ['nullable', 'in:'.implode(',', array_keys(Contrats::TYPES))], 'statut' => ['nullable', 'in:ACTIF,RESILIE'],
            'a_traiter' => ['nullable', 'boolean']]);
        $f['a_traiter'] = $request->boolean('a_traiter');

        return response()->json($this->contrats->lister(Connecte::depuis($request), $f));
    }

    public function contrat(Request $request, string $contrat): JsonResponse
    {
        return response()->json($this->contrats->detail(Connecte::depuis($request), $contrat));
    }

    public function creerContrat(Request $request): JsonResponse
    {
        $d = $request->validate([
            'site_id' => ['required', 'uuid'], 'fournisseur_id' => ['required', 'uuid'], 'objet' => ['required', 'string', 'min:3', 'max:250'],
            'type_contrat' => ['required', 'in:'.implode(',', array_keys(Contrats::TYPES))], 'reference' => ['nullable', 'string', 'max:60'],
            'date_debut' => ['required', 'date_format:Y-m-d'], 'date_fin' => ['required', 'date_format:Y-m-d'],
            'preavis_jours' => ['nullable', 'integer', 'min:0', 'max:365'], 'reconduction_tacite' => ['sometimes', 'boolean'],
            'montant_annuel' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'], 'devise' => ['sometimes', 'in:XAF,EUR,USD'],
            'responsable_id' => ['nullable', 'uuid'], 'commentaire' => ['nullable', 'string', 'max:2000'],
            'lieu_ids' => ['sometimes', 'array', 'max:500'], 'lieu_ids.*' => ['uuid'],
        ]);
        $c = Connecte::depuis($request);

        return response()->json($this->contrats->detail($c, $this->contrats->creer($c, $d)), 201);
    }

    public function modifierContrat(Request $request, string $contrat): JsonResponse
    {
        $d = $request->validate([
            'objet' => ['sometimes', 'string', 'min:3', 'max:250'], 'reference' => ['sometimes', 'nullable', 'string', 'max:60'],
            'type_contrat' => ['sometimes', 'in:'.implode(',', array_keys(Contrats::TYPES))],
            'preavis_jours' => ['sometimes', 'integer', 'min:0', 'max:365'], 'reconduction_tacite' => ['sometimes', 'boolean'],
            'montant_annuel' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999999'],
            'responsable_id' => ['sometimes', 'nullable', 'uuid'], 'commentaire' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lieu_ids' => ['sometimes', 'array', 'max:500'], 'lieu_ids.*' => ['uuid'],
        ]);
        $c = Connecte::depuis($request);
        $this->contrats->modifier($c, $contrat, $d);

        return response()->json($this->contrats->detail($c, $contrat));
    }

    public function renouveler(Request $request, string $contrat): JsonResponse
    {
        $d = $request->validate(['date_fin' => ['required', 'date_format:Y-m-d'],
            'montant_annuel' => ['nullable', 'numeric', 'min:0', 'max:99999999999999']]);
        $c = Connecte::depuis($request);
        $this->contrats->renouveler($c, $contrat, $d['date_fin'], $d['montant_annuel'] ?? null);

        return response()->json($this->contrats->detail($c, $contrat));
    }

    public function resilier(Request $request, string $contrat): JsonResponse
    {
        $d = $request->validate(['date_effet' => ['required', 'date_format:Y-m-d'], 'motif' => ['required', 'string', 'min:3', 'max:250']]);
        $c = Connecte::depuis($request);
        $preavis = $this->contrats->resilier($c, $contrat, $d['date_effet'], trim($d['motif']));

        return response()->json([...$this->contrats->detail($c, $contrat), ...$preavis]);
    }
}
