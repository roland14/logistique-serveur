<?php

namespace App\Modules\Achats\Http\Controllers;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Achats\Services\Performances;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Notation des fournisseurs : performance d'un fournisseur, classement, évaluations. */
class PerformancesController
{
    public function __construct(private readonly Performances $performances) {}

    /** ?mois=12 */
    public function show(Request $request, string $fournisseur): JsonResponse
    {
        $d = $request->validate(['mois' => ['nullable', 'integer', 'min:1', 'max:60']]);
        $f = DB::table('achats.fournisseurs')->where('id', $fournisseur)->first(['id', 'code', 'nom']);
        if ($f === null) {
            throw ErreurMetier::introuvable('Fournisseur introuvable.');
        }
        $evaluations = DB::table('achats.evaluations as e')->join('socle.utilisateurs as u', 'u.id', '=', 'e.evalue_par')
            ->leftJoin('achats.commandes as c', 'c.id', '=', 'e.commande_id')->where('e.fournisseur_id', $f->id)
            ->orderByDesc('e.cree_le')->limit(20)
            ->get(['e.id', 'c.numero as commande', 'e.qualite', 'e.delai', 'e.prix', 'e.service', 'e.commentaire', 'u.nom_complet as evalue_par', 'e.cree_le']);

        return response()->json(['code' => $f->code, 'nom' => $f->nom,
            ...$this->performances->calculer($f->id, (int) ($d['mois'] ?? 12)), 'dernieres_evaluations' => $evaluations]);
    }

    /** ?mois=12 */
    public function classement(Request $request): JsonResponse
    {
        $d = $request->validate(['mois' => ['nullable', 'integer', 'min:1', 'max:60']]);

        return response()->json($this->performances->classement((int) ($d['mois'] ?? 12)));
    }

    public function evaluer(Request $request, string $fournisseur): JsonResponse
    {
        $notes = ['required', 'integer', 'between:1,5'];
        $d = $request->validate([
            'commande_id' => ['sometimes', 'nullable', 'uuid'],
            'qualite' => $notes, 'delai' => $notes, 'prix' => $notes, 'service' => $notes,
            'commentaire' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $c = Connecte::depuis($request);
        $this->performances->evaluer($c, $fournisseur, $d);

        return response()->json($this->performances->calculer($fournisseur), 201);
    }
}
