<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Documents\Services\PageConnexion;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PageConnexionController
{
    public function __construct(private readonly PageConnexion $page) {}

    /** Public : ce que la page de connexion affiche. */
    public function lire(): JsonResponse
    {
        return response()->json(array_diff_key($this->page->lire(), ['defauts' => 1]), 200, ['Cache-Control' => 'public, max-age=60']);
    }

    /** Public : logo ou image de fond de la page de connexion. */
    public function image(string $quoi): Response
    {
        $i = $this->page->image($quoi) ?? throw ErreurMetier::introuvable('Aucune image.');

        return response($i['contenu'], 200, ['Content-Type' => $i['type'], 'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff']);
    }

    /** Réglages (avec les valeurs par défaut, pour l'écran de paramétrage). */
    public function reglages(): JsonResponse
    {
        return response()->json($this->page->lire());
    }

    public function enregistrer(Request $request): JsonResponse
    {
        $d = $request->validate([
            'nom_application' => ['nullable', 'string', 'max:30'], 'sigle' => ['nullable', 'string', 'max:12'],
            'titre_formulaire' => ['nullable', 'string', 'max:60'], 'sous_titre_formulaire' => ['nullable', 'string', 'max:200'],
            'aide' => ['nullable', 'string', 'max:300'], 'titre_panneau' => ['nullable', 'string', 'max:60'],
            'sous_titre_panneau' => ['nullable', 'string', 'max:80'], 'texte_panneau' => ['nullable', 'string', 'max:500'],
            'couleur_1' => ['nullable', 'string', 'max:7'], 'couleur_2' => ['nullable', 'string', 'max:7'],
            'annonce' => ['nullable', 'string', 'max:300'], 'contacts' => ['nullable', 'string', 'max:400'], 'annonce_niveau' => ['nullable', 'in:info,alerte'],
        ]);

        return response()->json($this->page->enregistrer(Connecte::depuis($request), $d));
    }

    public function envoyerImage(Request $request, string $quoi): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'max:'.($quoi === 'fond' ? 2048 : 1024), 'mimes:png,jpg,jpeg']]);

        return response()->json($this->page->enregistrerImage(Connecte::depuis($request), $quoi,
            (string) file_get_contents($request->file('image')->getRealPath())));
    }

    public function supprimerImage(Request $request, string $quoi): JsonResponse
    {
        return response()->json($this->page->supprimerImage(Connecte::depuis($request), $quoi));
    }
}
