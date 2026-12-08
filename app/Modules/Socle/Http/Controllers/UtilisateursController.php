<?php

namespace App\Modules\Socle\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Socle\Http\Requests\UtilisateurModificationRequest;
use App\Modules\Socle\Http\Requests\UtilisateurRequest;
use App\Modules\Socle\Http\Resources\AffectationResource;
use App\Modules\Socle\Http\Resources\UtilisateurResource;
use App\Modules\Socle\Models\Affectation;
use App\Modules\Socle\Models\Utilisateur;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Administration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/admin/utilisateurs : comptes (permission admin.utilisateurs.gerer). */
class UtilisateursController
{
    public function __construct(private readonly Administration $admin) {}

    public function index(Request $request): JsonResponse
    {
        $requete = Utilisateur::query()->orderBy('nom_complet');
        if ($r = trim((string) $request->query('recherche', ''))) {
            $motif = '%'.mb_strtolower($r).'%';
            $requete->where(fn ($q) => $q->whereRaw('lower(identifiant) like ?', [$motif])
                ->orWhereRaw('lower(nom_complet) like ?', [$motif])->orWhereRaw('lower(email) like ?', [$motif]));
        }
        if ($request->has('actif')) {
            $requete->where('actif', $request->boolean('actif'));
        }

        return Pagination::reponse($requete, $request, fn (Utilisateur $u) => (new UtilisateurResource($u))->resolve());
    }

    public function store(UtilisateurRequest $request): JsonResponse
    {
        [$u, $provisoire] = $this->admin->creerUtilisateur(Connecte::depuis($request), $request->validated());

        return response()->json(['utilisateur' => (new UtilisateurResource($u))->resolve(), 'mot_de_passe_provisoire' => $provisoire], 201);
    }

    public function show(Utilisateur $utilisateur): JsonResponse
    {
        return $this->detail($utilisateur);
    }

    public function update(UtilisateurModificationRequest $request, Utilisateur $utilisateur): JsonResponse
    {
        return $this->detail($this->admin->modifierUtilisateur(Connecte::depuis($request), $utilisateur, $request->validated()));
    }

    public function reinitialiser(Request $request, Utilisateur $utilisateur): JsonResponse
    {
        $provisoire = $this->admin->reinitialiserMotDePasse(Connecte::depuis($request), $utilisateur);

        return response()->json(['utilisateur' => (new UtilisateurResource($utilisateur->refresh()))->resolve(),
                                 'mot_de_passe_provisoire' => $provisoire]);
    }

    public function debloquer(Request $request, Utilisateur $utilisateur): JsonResponse
    {
        $u = $this->admin->debloquer(Connecte::depuis($request), $utilisateur)->refresh();

        return response()->json((new UtilisateurResource($u))->resolve());
    }

    /** Le compte et l'historique complet de ses droits. */
    private function detail(Utilisateur $u): JsonResponse
    {
        $affectations = Affectation::with(['role', 'sites'])->where('utilisateur_id', $u->id)->orderByDesc('date_debut')->get();

        return response()->json([...(new UtilisateurResource($u->refresh()))->resolve(),
            'affectations' => AffectationResource::collection($affectations)->resolve()]);
    }
}
