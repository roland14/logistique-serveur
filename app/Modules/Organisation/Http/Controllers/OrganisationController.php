<?php

namespace App\Modules\Organisation\Http\Controllers;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Http\Pagination;
use Illuminate\Database\QueryException;
use App\Modules\Organisation\Services\Organisation;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrganisationController
{
    public function __construct(private readonly Organisation $organisation) {}

    public function arbre(Request $r): JsonResponse
    {
        return response()->json(self::migree(fn () => $this->organisation->arbre($r->boolean('actives_seulement', false))));
    }

    public function modifierDirection(Request $r, string $direction_org): JsonResponse
    {
        $d = $r->validate(['localite_id' => ['present', 'nullable', 'uuid']]);

        return response()->json($this->organisation->modifierDirection(Connecte::depuis($r), $direction_org, $d));
    }

    public function departements(Request $r): JsonResponse
    {
        $f = $r->validate(['direction_id' => ['nullable', 'uuid']]);

        return response()->json($this->organisation->departements($f['direction_id'] ?? null, $r->boolean('actifs_seulement', false)));
    }

    public function creerDepartement(Request $r): JsonResponse
    {
        $d = $r->validate(['direction_id' => ['required', 'uuid'], 'parent_id' => ['nullable', 'uuid'], 'code' => ['nullable', 'string', 'max:20'],
            'nom' => ['required', 'string', 'min:2', 'max:150'], 'localite_id' => ['nullable', 'uuid']]);

        return response()->json($this->organisation->creerDepartement(Connecte::depuis($r), $d), 201);
    }

    public function modifierDepartement(Request $r, string $departement): JsonResponse
    {
        $d = $r->validate(['nom' => ['sometimes', 'string', 'min:2', 'max:150'], 'localite_id' => ['sometimes', 'nullable', 'uuid'],
            'actif' => ['sometimes', 'boolean'], 'code' => ['prohibited'], 'direction_id' => ['prohibited']]);

        return response()->json($this->organisation->modifierDepartement(Connecte::depuis($r), $departement, $d));
    }

    public function demandeurs(Request $r): JsonResponse
    {
        $f = $r->validate(['direction_id' => ['nullable', 'uuid'], 'departement_id' => ['nullable', 'uuid'], 'localite_id' => ['nullable', 'uuid'],
            'recherche' => ['nullable', 'string', 'max:100'], 'actifs' => ['nullable', 'in:oui,non,tous']]);

        return self::migree(fn () => Pagination::reponse($this->organisation->demandeurs($f), $r, fn ($x) => Organisation::demandeur($x)));
    }

    public function demandeur(string $demandeur): JsonResponse
    {
        return response()->json($this->organisation->lireDemandeur($demandeur));
    }

    private const CHAMPS = ['matricule' => ['nullable', 'string', 'max:30'], 'fonction' => ['nullable', 'string', 'max:150'],
        'telephone' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:150'], 'departement_id' => ['nullable', 'uuid'],
        'localite_id' => ['nullable', 'uuid'], 'utilisateur_id' => ['nullable', 'uuid']];

    public function creerDemandeur(Request $r): JsonResponse
    {
        $d = $r->validate(['nom' => ['required', 'string', 'min:2', 'max:150'], 'direction_id' => ['required', 'uuid'], ...self::CHAMPS]);

        return response()->json($this->organisation->creerDemandeur(Connecte::depuis($r), $d), 201);
    }

    public function modifierDemandeur(Request $r, string $demandeur): JsonResponse
    {
        $d = $r->validate(['nom' => ['sometimes', 'string', 'min:2', 'max:150'], 'direction_id' => ['sometimes', 'uuid'],
            'actif' => ['sometimes', 'boolean'], ...array_map(fn ($regles) => ['sometimes', ...$regles], self::CHAMPS)]);

        return response()->json($this->organisation->modifierDemandeur(Connecte::depuis($r), $demandeur, $d));
    }

    /** Tables de l'organisation absentes (migration L033 pas encore lancée) : un message clair plutôt qu'une erreur 500. */
    private static function migree(\Closure $f): mixed
    {
        try {
            return $f();
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? '') === '42P01' || ($e->errorInfo[0] ?? '') === '42703') {
                throw ErreurMetier::regle('MIGRATION_MANQUANTE',
                    "Les tables de l'organisation n'existent pas encore : lancez « php artisan migrate » dans le dossier du serveur.");
            }
            throw $e;
        }
    }
}
