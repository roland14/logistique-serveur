<?php

namespace App\Modules\Referentiels\Http\Controllers;

use App\Modules\Referentiels\Services\Codes;
use App\Modules\Referentiels\Services\Listes;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReferentielsController
{
    public function __construct(private readonly Listes $listes) {}

    // ------------------------------------------------------------------ localités
    public function localites(Request $r): JsonResponse
    {
        return response()->json($this->listes->localites($r->boolean('actives_seulement', false)));
    }

    public function creerLocalite(Request $r): JsonResponse
    {
        $d = $r->validate(['code' => ['nullable', 'string', 'max:20'], 'nom' => ['required', 'string', 'min:2', 'max:80'],
            'region' => ['nullable', 'string', 'max:80']]);

        return response()->json($this->listes->creerLocalite(Connecte::depuis($r), $d), 201);
    }

    public function modifierLocalite(Request $r, string $localite): JsonResponse
    {
        $d = $r->validate(['nom' => ['sometimes', 'string', 'min:2', 'max:80'], 'region' => ['sometimes', 'nullable', 'string', 'max:80'],
            'actif' => ['sometimes', 'boolean'], 'code' => ['prohibited']]);

        return response()->json($this->listes->modifierLocalite(Connecte::depuis($r), $localite, $d));
    }

    // ------------------------------------------------------------------ types de site
    public function typesSite(Request $r): JsonResponse
    {
        return response()->json($this->listes->typesSite($r->boolean('actifs_seulement', false)));
    }

    public function creerTypeSite(Request $r): JsonResponse
    {
        $d = $r->validate(['code' => ['nullable', 'string', 'max:20'], 'libelle' => ['required', 'string', 'min:2', 'max:80'],
            'ordre' => ['nullable', 'integer', 'min:0', 'max:9999']]);

        return response()->json($this->listes->creerTypeSite(Connecte::depuis($r), $d), 201);
    }

    public function modifierTypeSite(Request $r, string $code_type): JsonResponse
    {
        $d = $r->validate(['libelle' => ['sometimes', 'string', 'min:2', 'max:80'], 'ordre' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'actif' => ['sometimes', 'boolean'], 'code' => ['prohibited']]);

        return response()->json($this->listes->modifierTypeSite(Connecte::depuis($r), strtoupper($code_type), $d));
    }

    // ------------------------------------------------------------------ emplois
    public function emplois(Request $r): JsonResponse
    {
        return response()->json($this->listes->emplois($r->boolean('actifs_seulement', false)));
    }

    public function creerEmploi(Request $r): JsonResponse
    {
        $d = $r->validate(['code' => ['nullable', 'string', 'max:10'], 'libelle' => ['required', 'string', 'min:2', 'max:120'],
            'ordre' => ['nullable', 'integer', 'min:0', 'max:9999']]);

        return response()->json($this->listes->creerEmploi(Connecte::depuis($r), $d), 201);
    }

    public function modifierEmploi(Request $r, string $emploi): JsonResponse
    {
        $d = $r->validate(['code' => ['sometimes', 'string', 'max:10'], 'libelle' => ['sometimes', 'string', 'min:2', 'max:120'],
            'ordre' => ['sometimes', 'integer', 'min:0', 'max:9999'], 'actif' => ['sometimes', 'boolean']]);

        return response()->json($this->listes->modifierEmploi(Connecte::depuis($r), $emploi, $d));
    }

    // ------------------------------------------------------------------ codes automatiques

    /** ?type=famille|site|localite|direction|unite|type_site|emploi&nom=&parent_id= : code libre proposé (I01, II01, MB01…). */
    public function proposerCode(Request $r): JsonResponse
    {
        $d = $r->validate(['type' => ['required', Rule::in(Codes::types())], 'nom' => ['required', 'string', 'min:1', 'max:150'],
            'parent_id' => ['nullable', 'uuid']]);

        return response()->json(['code' => Codes::proposer($d['type'], $d['nom'], $d['parent_id'] ?? null)]);
    }

    /** ?famille_id= : référence que recevra le prochain article de cette famille (II001…). */
    public function prochaineReference(Request $r): JsonResponse
    {
        $d = $r->validate(['famille_id' => ['nullable', 'uuid']]);
        $prefixe = Codes::prefixeReference($d['famille_id'] ?? null);

        return response()->json(['prefixe' => $prefixe, 'reference' => Codes::prochaineReference($prefixe)]);
    }
}
