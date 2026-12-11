<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Modules\Documents\Services\Documents;
use App\Modules\Documents\Services\Etiquettes;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * /v1/documents/… : documents PDF et étiquettes. Le PDF s'ouvre dans le navigateur ; ?telecharger=1 pour l'enregistrer.
 */
class DocumentsController
{
    public function __construct(private readonly Documents $documents, private readonly Etiquettes $etiquettes) {}

    /** ?valeurs=0|1 : coûts et valeurs (par défaut sur les bons d'entrée et d'ajustement seulement). */
    public function bon(Request $request, string $piece): Response
    {
        $request->validate(['valeurs' => ['nullable', 'boolean']]);
        $valeurs = $request->has('valeurs') ? $request->boolean('valeurs') : null;

        return self::pdf($this->documents->bon(Connecte::depuis($request), $piece, $valeurs), $request);
    }

    public function commande(Request $request, string $commande): Response
    {
        return self::pdf($this->documents->commande(Connecte::depuis($request), $commande), $request);
    }

    public function expedition(Request $request, string $expedition): Response
    {
        return self::pdf($this->documents->expedition(Connecte::depuis($request), $expedition), $request);
    }

    /** ?ecarts=1 : état des écarts (réservé à ceux qui les voient) ; sinon feuille de comptage à l'aveugle. */
    public function inventaire(Request $request, string $inventaire): Response
    {
        $request->validate(['ecarts' => ['nullable', 'boolean']]);

        return self::pdf($this->documents->inventaire(Connecte::depuis($request), $inventaire, $request->boolean('ecarts')), $request);
    }

    public function demande(Request $request, string $demande): Response
    {
        return self::pdf($this->documents->demande(Connecte::depuis($request), $demande), $request);
    }

    public function retour(Request $request, string $retour): Response
    {
        return self::pdf($this->documents->retour(Connecte::depuis($request), $retour), $request);
    }

    public function consultation(Request $request, string $consultation): Response
    {
        return self::pdf($this->documents->consultation(Connecte::depuis($request), $consultation), $request);
    }

    /** ?article_ids[]=…&copies=1&decalage=0&cadre=0 */
    public function etiquettesArticles(Request $request): Response
    {
        $d = $request->validate([
            'article_ids' => ['required', 'array', 'min:1', 'max:300'],
            'article_ids.*' => ['uuid'],
            ...self::reglesPlanche(),
        ]);

        return self::pdf($this->etiquettes->articles(Connecte::depuis($request), $d['article_ids'], (int) ($d['copies'] ?? 1),
            (int) ($d['decalage'] ?? 0), $request->boolean('cadre')), $request);
    }

    /** ?conditionnement_ids[]=…&copies=1&decalage=0&cadre=0 */
    public function etiquettesConditionnements(Request $request): Response
    {
        $d = $request->validate([
            'conditionnement_ids' => ['required', 'array', 'min:1', 'max:300'],
            'conditionnement_ids.*' => ['uuid'],
            ...self::reglesPlanche(),
        ]);

        return self::pdf($this->etiquettes->conditionnements(Connecte::depuis($request), $d['conditionnement_ids'],
            (int) ($d['copies'] ?? 1), (int) ($d['decalage'] ?? 0), $request->boolean('cadre')), $request);
    }

    /** ?site_id=…&emplacement_ids[]=… (sans liste : tous les emplacements actifs du site) */
    public function etiquettesEmplacements(Request $request): Response
    {
        $d = $request->validate([
            'site_id' => ['required', 'uuid'],
            'emplacement_ids' => ['nullable', 'array', 'max:500'],
            'emplacement_ids.*' => ['uuid'],
            ...self::reglesPlanche(),
        ]);

        return self::pdf($this->etiquettes->emplacements(Connecte::depuis($request), $d['site_id'], $d['emplacement_ids'] ?? null,
            (int) ($d['decalage'] ?? 0), $request->boolean('cadre')), $request);
    }

    /** Étiquettes du matériel d'un bon : une par numéro de série, sinon « copies » par ligne. */
    public function etiquettesBon(Request $request, string $piece): Response
    {
        $d = $request->validate(self::reglesPlanche());

        return self::pdf($this->etiquettes->bon(Connecte::depuis($request), $piece, (int) ($d['copies'] ?? 1),
            (int) ($d['decalage'] ?? 0), $request->boolean('cadre')), $request);
    }

    private static function reglesPlanche(): array
    {
        return [
            'copies' => ['nullable', 'integer', 'min:1', 'max:100'],
            'decalage' => ['nullable', 'integer', 'min:0', 'max:200'],
            'cadre' => ['nullable', 'boolean'],
        ];
    }

    /** @param  array{nom: string, contenu: string}  $document */
    private static function pdf(array $document, Request $request): Response
    {
        $mode = $request->boolean('telecharger') ? 'attachment' : 'inline';
        $nom = preg_replace('/[^A-Za-z0-9._-]/', '_', $document['nom']);

        return response($document['contenu'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "{$mode}; filename=\"{$nom}\"",
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
