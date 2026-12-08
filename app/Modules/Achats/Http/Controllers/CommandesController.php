<?php

namespace App\Modules\Achats\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Achats\Http\Requests\CommandeRequest;
use App\Modules\Achats\Http\Requests\ReceptionCommandeRequest;
use App\Modules\Achats\Services\Approvisionnement;
use App\Modules\Achats\Services\Commandes;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Http\Requests\AnnulationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/achats/commandes : saisie, modification, validation, réception, clôture du reliquat, annulation. */
class CommandesController
{
    public function __construct(private readonly Commandes $commandes) {}

    /** ?site_id=&fournisseur_id=&statut=&a_recevoir=1&en_retard=1&recherche=&page=&taille= */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'site_id' => ['nullable', 'uuid'],
            'fournisseur_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:SAISIE,VALIDEE,CLOTUREE,ANNULEE'],
            'a_recevoir' => ['nullable', 'boolean'],
            'en_retard' => ['nullable', 'boolean'],
            'recherche' => ['nullable', 'string', 'max:100'],
        ]);
        $f['a_recevoir'] = $request->boolean('a_recevoir');
        $f['en_retard'] = $request->boolean('en_retard');

        return Pagination::reponse($this->commandes->lister(Connecte::depuis($request), $f), $request, fn ($x) => Commandes::resume($x));
    }

    public function show(Request $request, string $commande): JsonResponse
    {
        return response()->json($this->commandes->detail(Connecte::depuis($request), $commande));
    }

    public function store(CommandeRequest $request): JsonResponse
    {
        $c = Connecte::depuis($request);
        $commande = $this->commandes->saisir($c, $request->validated());

        return response()->json($this->commandes->detail($c, $commande->id), 201);
    }

    public function update(CommandeRequest $request, string $commande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->commandes->modifier($c, $commande, $request->validated());

        return response()->json($this->commandes->detail($c, $commande));
    }

    public function valider(Request $request, string $commande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->commandes->valider($c, $commande);

        return response()->json($this->commandes->detail($c, $commande));
    }

    public function receptionner(ReceptionCommandeRequest $request, string $commande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $r = $this->commandes->receptionner($c, $commande, $request->validated());

        return response()->json([...$this->commandes->detail($c, $commande), 'bon_entree' => $r['bon_entree'],
            'bon_entree_id' => $r['piece_id']], 201);
    }

    public function cloturer(AnnulationRequest $request, string $commande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->commandes->cloturer($c, $commande, trim($request->validated('motif')));

        return response()->json($this->commandes->detail($c, $commande));
    }

    public function annuler(AnnulationRequest $request, string $commande): JsonResponse
    {
        $c = Connecte::depuis($request);
        $this->commandes->annuler($c, $commande, trim($request->validated('motif')));

        return response()->json($this->commandes->detail($c, $commande));
    }

    /** Articles sous leur seuil minimum sur ce site, avec la quantité à commander. ?site_id= (obligatoire) */
    public function suggestions(Request $request, Approvisionnement $approvisionnement): JsonResponse
    {
        $f = $request->validate(['site_id' => ['required', 'uuid']]);

        return response()->json($approvisionnement->suggestions(Connecte::depuis($request), $f['site_id']));
    }
}
