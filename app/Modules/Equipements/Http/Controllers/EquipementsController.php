<?php

namespace App\Modules\Equipements\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Equipements\Services\Installations;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/equipements : lieux, poses, déposes, remplacements, parcours d'un appareil. */
class EquipementsController
{
    public function __construct(private readonly Installations $installations) {}

    private const TYPES = 'in:SITE_TECHNIQUE,CLIENT,AGENCE,AUTRE';

    public function lieux(Request $request): JsonResponse
    {
        $f = $request->validate(['site_id' => ['nullable', 'uuid'], 'type_lieu' => ['nullable', self::TYPES],
            'recherche' => ['nullable', 'string', 'max:100'], 'avec_inactifs' => ['nullable', 'boolean']]);
        $f['avec_inactifs'] = $request->boolean('avec_inactifs');

        return Pagination::reponse($this->installations->lieux(Connecte::depuis($request), $f), $request, fn ($l) => Installations::lieu($l));
    }

    public function lieu(Request $request, string $lieu): JsonResponse
    {
        return response()->json($this->installations->detailLieu(Connecte::depuis($request), $lieu));
    }

    public function creerLieu(Request $request): JsonResponse
    {
        $d = $request->validate(['code' => ['required', 'string', 'max:30'], 'nom' => ['required', 'string', 'min:2', 'max:150'],
            'type_lieu' => ['required', self::TYPES], 'site_id' => ['required', 'uuid'], 'adresse' => ['nullable', 'string', 'max:250'],
            'client' => ['nullable', 'string', 'max:150'], 'reference_contrat' => ['nullable', 'string', 'max:60'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180']]);
        $c = Connecte::depuis($request);

        return response()->json($this->installations->detailLieu($c, $this->installations->creerLieu($c, $d)), 201);
    }

    public function modifierLieu(Request $request, string $lieu): JsonResponse
    {
        $d = $request->validate(['code' => ['prohibited'], 'nom' => ['sometimes', 'string', 'min:2', 'max:150'], 'type_lieu' => ['sometimes', self::TYPES],
            'site_id' => ['sometimes', 'uuid'], 'adresse' => ['sometimes', 'nullable', 'string', 'max:250'],
            'client' => ['sometimes', 'nullable', 'string', 'max:150'], 'reference_contrat' => ['sometimes', 'nullable', 'string', 'max:60'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'], 'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'actif' => ['sometimes', 'boolean']]);
        $c = Connecte::depuis($request);
        $this->installations->modifierLieu($c, $lieu, $d);

        return response()->json($this->installations->detailLieu($c, $lieu));
    }

    public function poses(Request $request): JsonResponse
    {
        $f = $request->validate(['lieu_id' => ['nullable', 'uuid'], 'site_id' => ['nullable', 'uuid'], 'article_id' => ['nullable', 'uuid'],
            'statut' => ['nullable', 'in:EN_SERVICE,DEPOSE'], 'recherche' => ['nullable', 'string', 'max:80']]);

        return Pagination::reponse($this->installations->poses(Connecte::depuis($request), $f), $request, fn ($p) => Installations::pose($p));
    }

    public function poser(Request $request): JsonResponse
    {
        $d = $request->validate(['lieu_id' => ['required', 'uuid'], 'article_id' => ['required', 'uuid'], 'numero_serie' => ['required', 'string', 'max:80'],
            'date_pose' => ['nullable', 'date_format:Y-m-d'], 'commentaire' => ['nullable', 'string', 'max:2000']]);
        $c = Connecte::depuis($request);

        return response()->json($this->installations->detailPose($c, $this->installations->poser($c, $d)), 201);
    }

    private static function reglesDepose(): array
    {
        return ['etat_retour' => ['required', 'in:BON,DEFECTUEUX,HS'], 'commentaire' => ['nullable', 'string', 'max:2000'],
            'retour_magasin' => ['sometimes', 'boolean'], 'site_id' => ['nullable', 'uuid'], 'emplacement_id' => ['nullable', 'uuid']];
    }

    public function deposer(Request $request, string $pose): JsonResponse
    {
        $d = $request->validate([...self::reglesDepose(), 'motif_depose' => ['required', 'in:PANNE,RESILIATION,AUTRE'],
            'date_depose' => ['nullable', 'date_format:Y-m-d']]);
        $c = Connecte::depuis($request);
        $this->installations->deposer($c, $pose, $d);

        return response()->json($this->installations->detailPose($c, $pose));
    }

    public function remplacer(Request $request, string $pose): JsonResponse
    {
        $d = $request->validate([...self::reglesDepose(), 'numero_serie' => ['required', 'string', 'max:80'], 'article_id' => ['nullable', 'uuid'],
            'date' => ['nullable', 'date_format:Y-m-d']]);
        $c = Connecte::depuis($request);
        $nouvelle = $this->installations->remplacer($c, $pose, $d);

        return response()->json(['ancienne' => $this->installations->detailPose($c, $pose),
            'nouvelle' => $this->installations->detailPose($c, $nouvelle)], 201);
    }

    /** ?article_id=&numero= */
    public function parcours(Request $request): JsonResponse
    {
        $f = $request->validate(['article_id' => ['required', 'uuid'], 'numero' => ['required', 'string', 'max:80']]);

        return response()->json($this->installations->parcoursAppareil(Connecte::depuis($request), $f['article_id'], $f['numero']));
    }
}
