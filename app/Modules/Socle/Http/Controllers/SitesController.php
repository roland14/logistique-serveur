<?php

namespace App\Modules\Socle\Http\Controllers;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Http\Requests\SiteRequest;
use App\Modules\Socle\Http\Resources\SiteResource;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Securite\Droits;
use App\Modules\Socle\Services\Referentiels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/sites : chacun voit les sites de son périmètre ; qui gère les sites les voit tous. */
class SitesController
{
    public function __construct(private readonly Referentiels $referentiels) {}

    private function visibles(Request $request): array|string
    {
        $droits = Connecte::depuis($request)->droits();

        return $droits->a('referentiels.sites.gerer') ? Droits::TOUS : $droits->perimetre();
    }

    public function index(Request $request): JsonResponse
    {
        $visibles = $this->visibles($request);
        $requete = Site::query()->orderBy('code');
        if ($visibles !== Droits::TOUS) {
            $requete->whereIn('id', $visibles);
        }
        if ($request->boolean('actifs_seulement')) {
            $requete->where('actif', true);
        }

        return response()->json(SiteResource::collection($requete->get())->resolve());
    }

    public function show(Request $request, Site $site): JsonResponse
    {
        $visibles = $this->visibles($request);
        if ($visibles !== Droits::TOUS && ! in_array($site->id, $visibles, true)) {
            throw ErreurMetier::introuvable('Site introuvable.');       // même réponse qu'un site inexistant
        }

        return response()->json((new SiteResource($site))->resolve());
    }

    public function store(SiteRequest $request): JsonResponse
    {
        $s = $this->referentiels->creerSite(Connecte::depuis($request), $request->validated());

        return response()->json((new SiteResource($s))->resolve(), 201);
    }

    public function update(SiteRequest $request, Site $site): JsonResponse
    {
        $s = $this->referentiels->modifierSite(Connecte::depuis($request), $site, $request->validated());

        return response()->json((new SiteResource($s))->resolve());
    }
}
