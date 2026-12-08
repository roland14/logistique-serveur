<?php

namespace App\Modules\Fichiers\Http\Controllers;

use App\Modules\Fichiers\Services\PiecesJointes;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /v1/fichiers : pièces jointes d'un objet (bon, commande, demande, véhicule, expédition…). */
class FichiersController
{
    public function __construct(private readonly PiecesJointes $pieces) {}

    /** ?entite=piece&entite_id=…&avec_retires=1 */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['entite' => ['required', 'string', 'max:30'], 'entite_id' => ['required', 'uuid'],
            'avec_retires' => ['nullable', 'boolean']]);

        return response()->json($this->pieces->lister(Connecte::depuis($request), $f['entite'], $f['entite_id'], $request->boolean('avec_retires')));
    }

    /** Formulaire multipart : entite, entite_id, fichier, description */
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['entite' => ['required', 'string', 'max:30'], 'entite_id' => ['required', 'uuid'],
            'fichier' => ['required', 'file', 'max:10240'], 'description' => ['nullable', 'string', 'max:250']]);
        $c = Connecte::depuis($request);
        $id = $this->pieces->ajouter($c, $d['entite'], $d['entite_id'], $request->file('fichier'), $d['description'] ?? null);

        return response()->json(collect($this->pieces->lister($c, $d['entite'], $d['entite_id'], true))->firstWhere('id', $id), 201);
    }

    public function contenu(Request $request, string $fichier): StreamedResponse
    {
        return $this->pieces->telecharger(Connecte::depuis($request), $fichier);
    }

    public function retirer(Request $request, string $fichier): JsonResponse
    {
        $d = $request->validate(['motif' => ['required', 'string', 'min:5', 'max:250']]);

        return response()->json($this->pieces->retirer(Connecte::depuis($request), $fichier, trim($d['motif'])));
    }
}
