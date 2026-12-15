<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Imports\Services\Importateur;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * /v1/imports/{type} : familles, articles, conditionnements, fournisseurs, vehicules, stock_initial.
 *  - GET  /v1/imports/{type}/modele : modèle CSV à remplir (s'ouvre dans Excel) ;
 *  - POST /v1/imports/{type} (fichier, appliquer=0|1) : simulation par défaut, enregistrement avec appliquer=1 ;
 *  - POST /v1/imports/{type}/lignes (JSON : nom, entetes, lignes [{numero, valeurs}], appliquer) : les lignes corrigées à
 *    l'écran après un contrôle, traitées exactement comme celles d'un fichier.
 * Les droits sont ceux de la saisie à l'écran (vérifiés par le service, ligne par ligne).
 */
class ImportsController
{
    public function __construct(private readonly Importateur $importateur) {}

    public function modele(string $type): Response
    {
        return response(Importateur::modele($type), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"modele-{$type}.csv\"",
        ]);
    }

    public function importer(Request $request, string $type): JsonResponse
    {
        $request->validate([
            'fichier' => ['required', 'file', 'max:10240'],
            'appliquer' => ['nullable', 'boolean'],
            'mettre_a_jour' => ['nullable', 'boolean'],
        ]);
        $fichier = $request->file('fichier');

        return response()->json($this->importateur->importer(Connecte::depuis($request), $type, $fichier->getRealPath(),
            $fichier->getClientOriginalName(), $request->boolean('appliquer'), $request->boolean('mettre_a_jour')));
    }

    public function importerLignes(Request $request, string $type): JsonResponse
    {
        if ($type === 'historique') {
            throw ErreurMetier::regle('CORRECTION_IMPOSSIBLE', "L'historique se corrige dans le fichier Excel, puis se réimporte.");
        }
        $d = $request->validate([
            'nom' => ['required', 'string', 'max:200'],
            'entetes' => ['required', 'array', 'min:1', 'max:40'],
            'entetes.*' => ['required', 'string', 'max:60', 'distinct'],
            'lignes' => ['required', 'array', 'min:1', 'max:'.Importateur::MAX_LIGNES_CORRIGEABLES],
            'lignes.*.numero' => ['required', 'integer', 'min:1', 'distinct'],
            'lignes.*.valeurs' => ['present', 'array'],
            'lignes.*.valeurs.*' => ['nullable', 'string', 'max:1000'],
            'appliquer' => ['nullable', 'boolean'],
            'mettre_a_jour' => ['nullable', 'boolean'],
        ]);
        $entetes = array_values($d['entetes']);
        $lignes = [];
        foreach ($d['lignes'] as $l) {
            $valeurs = [];
            foreach ($entetes as $e) {
                $valeurs[$e] = trim((string) ($l['valeurs'][$e] ?? ''));
            }
            $lignes[(int) $l['numero']] = $valeurs;
        }
        ksort($lignes);

        return response()->json($this->importateur->importerLignes(Connecte::depuis($request), $type, $entetes, $lignes,
            $d['nom'].' (corrigé à l\'écran)', $request->boolean('appliquer'), $request->boolean('mettre_a_jour')));
    }
}
