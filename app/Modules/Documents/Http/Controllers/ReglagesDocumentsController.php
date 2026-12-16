<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Documents\Services\Apercu;
use App\Modules\Documents\Services\ReglagesDocuments;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ReglagesDocumentsController
{
    public function __construct(private readonly ReglagesDocuments $reglages, private readonly Apercu $apercu) {}

    public function lire(): JsonResponse
    {
        return response()->json($this->reglages->tout());
    }

    public function enregistrer(Request $request): JsonResponse
    {
        $d = $request->validate([
            'general' => ['nullable', 'array'],
            'general.societe' => ['nullable', 'string', 'max:120'],
            'general.service' => ['nullable', 'string', 'max:120'],
            'general.adresse' => ['nullable', 'string', 'max:250'],
            'general.contact' => ['nullable', 'string', 'max:250'],
            'general.pied' => ['nullable', 'string', 'max:200'],
            'general.pied_2' => ['nullable', 'string', 'max:250'],
            'general.couleur' => ['nullable', 'string', 'max:7'],
            'general.qr' => ['nullable', 'boolean'],
            'general.etiquettes_qr' => ['nullable', 'boolean'],
            'general.adresse_application' => ['nullable', 'string', 'max:200'],
            'modeles' => ['nullable', 'array'],
            'modeles.*.titre' => ['nullable', 'string', 'max:80'],
            'modeles.*.signatures' => ['nullable', 'array', 'max:4'],
            'modeles.*.signatures.*' => ['nullable', 'string', 'max:60'],
            'modeles.*.texte_bas' => ['nullable', 'string', 'max:1500'],
            'modeles.*.pied' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json($this->reglages->enregistrer(Connecte::depuis($request), $d));
    }

    public function envoyerLogo(Request $request): JsonResponse
    {
        $request->validate(['logo' => ['required', 'file', 'max:1024', 'mimes:png,jpg,jpeg']]);

        return response()->json($this->reglages->enregistrerLogo(Connecte::depuis($request),
            (string) file_get_contents($request->file('logo')->getRealPath())));
    }

    public function supprimerLogo(Request $request): JsonResponse
    {
        return response()->json($this->reglages->supprimerLogo(Connecte::depuis($request)));
    }

    /** Le logo enregistré (aperçu à l'écran). */
    public function logo(): Response
    {
        $f = $this->reglages->fichierLogo() ?? throw ErreurMetier::introuvable('Aucun logo.');

        return response($f['contenu'], 200, ['Content-Type' => $f['type'], 'Cache-Control' => 'private, max-age=60',
            'X-Content-Type-Options' => 'nosniff']);
    }

    public function apercu(Request $request, string $modele): Response
    {
        $c = Connecte::depuis($request);
        $doc = $this->apercu->modele($modele, (string) DB::table('socle.utilisateurs')->where('id', $c->id())->value('nom_complet'));

        return response($doc['contenu'], 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$doc['nom'].'"', 'Cache-Control' => 'no-store']);
    }
}
