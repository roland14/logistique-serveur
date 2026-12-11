<?php

namespace App\Modules\AchatsArticles\Http\Controllers;

use App\Modules\Achats\Services\ArticlesFournisseurs;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ArticlesFournisseursController
{
    public function __construct(private readonly ArticlesFournisseurs $liens) {}

    private const CHAMPS = [
        'reference_fournisseur' => ['sometimes', 'nullable', 'string', 'max:60'],
        'dernier_prix' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
        'devise' => ['sometimes', 'string', 'size:3'],
        'delai_jours' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:730'],
        'principal' => ['sometimes', 'boolean'],
    ];

    public function duArticle(string $article_af): JsonResponse
    {
        return response()->json($this->liens->duArticle($article_af));
    }

    public function duFournisseur(Request $r, string $fournisseur_af): JsonResponse
    {
        return response()->json($this->liens->duFournisseur($fournisseur_af, $r->query('recherche')));
    }

    /** Avant d'enregistrer un bon de commande : quels articles n'ont jamais été achetés chez ce fournisseur ? */
    public function nouveaux(Request $r, string $fournisseur_af): JsonResponse
    {
        $d = $r->validate(['article_ids' => ['present', 'array', 'max:500'], 'article_ids.*' => ['uuid']]);

        return response()->json(['article_ids' => ArticlesFournisseurs::nouveauxPourCommande($fournisseur_af, $d['article_ids'])]);
    }

    public function enregistrer(Request $r, string $article_af): JsonResponse
    {
        $d = $r->validate(['fournisseur_id' => ['required', 'uuid'], ...self::CHAMPS]);

        return response()->json($this->liens->enregistrer(Connecte::depuis($r), $article_af, $d), 201);
    }

    public function modifier(Request $r, string $lien): JsonResponse
    {
        return response()->json($this->liens->modifier(Connecte::depuis($r), $lien, $r->validate(self::CHAMPS)));
    }

    public function retirer(Request $r, string $lien): Response
    {
        $this->liens->retirer(Connecte::depuis($r), $lien);

        return response()->noContent();
    }
}
