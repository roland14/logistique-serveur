<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Modules\Imports\Services\Importateur;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * /v1/imports/{type} : familles, articles, conditionnements, fournisseurs, vehicules, stock_initial.
 *  - GET  /v1/imports/{type}/modele : modèle CSV à remplir (s'ouvre dans Excel) ;
 *  - POST /v1/imports/{type} (fichier, appliquer=0|1) : simulation par défaut, enregistrement avec appliquer=1.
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
}
