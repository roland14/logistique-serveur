<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Catalogue\Http\Requests\ArticleRequest;
use App\Modules\Catalogue\Http\Requests\CodeRequest;
use App\Modules\Catalogue\Http\Resources\ArticleResource;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Services\Catalogue;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** /v1/catalogue/articles : consultation pour tous, gestion réservée (catalogue.articles.gerer). */
class ArticlesController
{
    public function __construct(private readonly Catalogue $catalogue) {}

    /**
     * Recherche (sert aussi à l'autocomplétion) : ?recherche=fibre cable&famille_id=&type_article=&mode_suivi=
     * &actif=oui|non|tous (oui par défaut)&page=&taille=
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'recherche' => ['nullable', 'string', 'max:100'],
            'famille_id' => ['nullable', 'uuid'],
            'type_article' => ['nullable', 'in:CONSOMMABLE,EQUIPEMENT,OUTILLAGE,PIECE_VEHICULE'],
            'mode_suivi' => ['nullable', 'in:AUCUN,SERIE,LOT'],
            'actif' => ['nullable', 'in:oui,non,tous'],
        ]);
        $requete = $this->catalogue->rechercher($request->only(['recherche', 'famille_id', 'type_article', 'mode_suivi', 'actif']));

        return Pagination::reponse($requete, $request, fn (Article $a) => (new ArticleResource($a))->resolve());
    }

    /** Lecture à la douchette ou saisie d'un ancien code. */
    public function parCode(string $valeur): JsonResponse
    {
        [$article, $correspondance] = $this->catalogue->parCode($valeur);

        return response()->json(['article' => $this->fiche($article), 'code_lu' => $valeur, 'correspondance' => $correspondance]);
    }

    public function show(Article $article): JsonResponse
    {
        return response()->json($this->fiche($article));
    }

    public function store(ArticleRequest $request): JsonResponse
    {
        return response()->json($this->fiche($this->catalogue->creerArticle(Connecte::depuis($request), $request->validated())), 201);
    }

    public function update(ArticleRequest $request, Article $article): JsonResponse
    {
        return response()->json($this->fiche($this->catalogue->modifierArticle(Connecte::depuis($request), $article, $request->validated())));
    }

    public function destroy(Request $request, Article $article): Response
    {
        $this->catalogue->supprimerArticle(Connecte::depuis($request), $article);

        return response()->noContent();
    }

    public function ajouterCode(CodeRequest $request, Article $article): JsonResponse
    {
        return response()->json($this->fiche($this->catalogue->ajouterCode(Connecte::depuis($request), $article, $request->validated())), 201);
    }

    public function retirerCode(Request $request, Article $article, string $codeArticle): JsonResponse
    {
        return response()->json($this->fiche($this->catalogue->retirerCode(Connecte::depuis($request), $article, $codeArticle)));
    }

    private function fiche(Article $a): array
    {
        return (new ArticleResource($a->refresh()->load(['famille', 'unite', 'codes'])))->complet()->resolve();
    }
}
