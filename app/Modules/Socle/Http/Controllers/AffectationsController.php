<?php

namespace App\Modules\Socle\Http\Controllers;

use App\Modules\Socle\Http\Requests\AffectationModificationRequest;
use App\Modules\Socle\Http\Requests\AffectationRequest;
use App\Modules\Socle\Http\Resources\AffectationResource;
use App\Modules\Socle\Models\Affectation;
use App\Modules\Socle\Models\Utilisateur;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Administration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Droits d'un utilisateur : rôle + sites (ou tous les sites) + période (permission admin.affectations.gerer). */
class AffectationsController
{
    public function __construct(private readonly Administration $admin) {}

    public function index(Request $request, Utilisateur $utilisateur): JsonResponse
    {
        $requete = Affectation::with(['role', 'sites'])->where('utilisateur_id', $utilisateur->id)->orderByDesc('date_debut');
        if (! $request->boolean('historique', true)) {
            $requete->enCours();
        }

        return response()->json(AffectationResource::collection($requete->get())->resolve());
    }

    public function store(AffectationRequest $request, Utilisateur $utilisateur): JsonResponse
    {
        $a = $this->admin->attribuer(Connecte::depuis($request), $utilisateur, $request->validated());

        return response()->json((new AffectationResource($a->load(['role', 'sites'])))->resolve(), 201);
    }

    public function update(AffectationModificationRequest $request, Affectation $affectation): JsonResponse
    {
        $a = $this->admin->modifierAffectation(Connecte::depuis($request), $affectation, $request->validated());

        return response()->json((new AffectationResource($a->refresh()->load(['role', 'sites'])))->resolve());
    }

    public function destroy(Request $request, Affectation $affectation): JsonResponse
    {
        $a = $this->admin->retirer(Connecte::depuis($request), $affectation);

        return response()->json((new AffectationResource($a->refresh()->load(['role', 'sites'])))->resolve());
    }
}
