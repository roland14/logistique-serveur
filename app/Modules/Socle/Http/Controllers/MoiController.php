<?php

namespace App\Modules\Socle\Http\Controllers;

use App\Modules\Socle\Http\Resources\AffectationResource;
use App\Modules\Socle\Http\Resources\UtilisateurResource;
use App\Modules\Socle\Models\Affectation;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Securite\Droits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /v1/moi : qui je suis, ce que je peux faire, sur quels sites (le frontend construit ses menus avec). */
class MoiController
{
    public function __invoke(Request $request): JsonResponse
    {
        $c = Connecte::depuis($request);
        $droits = $c->droits();
        $perimetre = $droits->perimetre();
        $voirTout = $perimetre === Droits::TOUS || $droits->a('referentiels.sites.gerer');

        $sites = Site::query()->orderBy('code')
            ->when(! $voirTout, fn ($q) => $q->whereIn('id', $perimetre === Droits::TOUS ? [] : $perimetre))
            ->get(['id', 'code', 'nom']);
        $affectations = Affectation::with(['role', 'sites'])->where('utilisateur_id', $c->id())->enCours()
            ->orderBy('date_debut')->get();

        return response()->json([
            'utilisateur' => new UtilisateurResource($c->utilisateur),
            'affectations' => AffectationResource::collection($affectations),
            'permissions' => (object) $droits->enTableau(),
            'sites' => $sites->map(fn ($s) => ['id' => $s->id, 'code' => $s->code, 'nom' => $s->nom]),
            'tous_sites' => $perimetre === Droits::TOUS,
        ]);
    }
}
