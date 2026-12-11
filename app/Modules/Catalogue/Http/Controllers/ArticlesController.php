<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Referentiels\Services\Codes;
use App\Modules\Referentiels\Services\SousFamilles;
use App\Commun\Http\Pagination;
use App\Modules\Catalogue\Http\Requests\ArticleRequest;
use App\Modules\Catalogue\Http\Requests\CodeRequest;
use App\Modules\Catalogue\Http\Resources\ArticleResource;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Services\Catalogue;
use App\Modules\Catalogue\Services\Conditionnements;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** /v1/catalogue/articles : consultation pour tous, gestion réservée (catalogue.articles.gerer). */
class ArticlesController
{
    public function __construct(private readonly Catalogue $catalogue, private readonly Conditionnements $conditionnements) {}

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
            'fournisseur_id' => ['nullable', 'uuid'],
            'sans_fournisseur' => ['nullable', 'in:0,1,true,false'],
        ]);
        $requete = $this->catalogue->rechercher($request->only(['recherche', 'famille_id', 'type_article', 'mode_suivi', 'actif', 'fournisseur_id', 'sans_fournisseur']));

        return Pagination::reponse($requete, $request, fn (Article $a) => (new ArticleResource(self::relationsJointes($a)))->resolve());
    }

    /** Unité, famille et fournisseur lus dans la même requête que l'article (voir Catalogue::rechercher). */
    private static function relationsJointes(Article $a): Article
    {
        $a->setRelation('unite', (new \App\Modules\Catalogue\Models\Unite())->forceFill(['id' => $a->unite_id, 'code' => $a->j_unite_code,
            'decimales' => (int) $a->j_unite_decimales]));
        $a->setRelation('famille', $a->famille_id ? (new \App\Modules\Catalogue\Models\Famille())->forceFill(['id' => $a->famille_id,
            'code' => $a->j_famille_code, 'nom' => $a->j_famille_nom]) : null);
        $a->setRelation('fournisseur', $a->fournisseur_id ? (new \App\Modules\Achats\Models\Fournisseur())->forceFill(['id' => $a->fournisseur_id,
            'code' => $a->j_fournisseur_code, 'nom' => $a->j_fournisseur_nom]) : null);

        return $a;
    }

    /** Lecture à la douchette ou saisie d'un ancien code. */
    public function parCode(string $valeur): JsonResponse
    {
        [$article, $correspondance, $conditionnement] = $this->catalogue->parCode($valeur);

        // Carton lu : « conditionnement » dit combien d'unités il contient (une lecture = un carton)
        return response()->json(['article' => $this->fiche($article), 'code_lu' => $valeur, 'correspondance' => $correspondance,
            'conditionnement' => $conditionnement, 'quantite' => $conditionnement['quantite'] ?? 1]);
    }

    public function show(Article $article): JsonResponse
    {
        return response()->json($this->fiche($article));
    }

    public function store(ArticleRequest $request): JsonResponse
    {
        $d = $request->validated();
        $article = DB::transaction(function () use ($request, $d) {
            $d['famille_id'] = app(SousFamilles::class)->pourArticle(Connecte::depuis($request), $d['famille_id'] ?? null);
            if (trim((string) ($d['reference'] ?? '')) === '') {
                $d['reference'] = Codes::reserverReference($d['famille_id'] ?? null);
            }

            return $this->catalogue->creerArticle(Connecte::depuis($request), $d);
        });

        return response()->json($this->fiche($article), 201);
    }

    public function update(ArticleRequest $request, Article $article): JsonResponse
    {
        $d = $request->validated();
        $a = DB::transaction(function () use ($request, $article, $d) {
            if (array_key_exists('famille_id', $d)) {
                $d['famille_id'] = app(SousFamilles::class)->pourArticle(Connecte::depuis($request), $d['famille_id']);
            }

            return $this->catalogue->modifierArticle(Connecte::depuis($request), $article, $d);
        });

        return response()->json($this->fiche($a));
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

    // ------------------------------------------------------------------ conditionnements

    /** ?actifs_seulement=1 */
    public function conditionnements(Request $request, Article $article): JsonResponse
    {
        return response()->json(Conditionnements::lister($article->id, $request->boolean('actifs_seulement')));
    }

    public function ajouterConditionnement(Request $request, Article $article): JsonResponse
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'min:1', 'max:20'],
            'libelle' => ['sometimes', 'nullable', 'string', 'max:80'],
            'quantite' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'code_barres' => ['sometimes', 'nullable', 'string', 'max:60'],
            'par_defaut' => ['sometimes', 'boolean'],
        ]);
        $this->conditionnements->creer(Connecte::depuis($request), $article, $d);

        return response()->json($this->fiche($article), 201);
    }

    public function modifierConditionnement(Request $request, string $conditionnement): JsonResponse
    {
        $d = $request->validate([
            'libelle' => ['sometimes', 'nullable', 'string', 'max:80'],
            'quantite' => ['sometimes', 'numeric'],
            'code_barres' => ['sometimes', 'nullable', 'string', 'max:60'],
            'par_defaut' => ['sometimes', 'boolean'],
            'actif' => ['sometimes', 'boolean'],
        ]);
        $k = $this->conditionnements->modifier(Connecte::depuis($request), $conditionnement, $d);

        return response()->json(Conditionnements::sortie($k));
    }

    private function fiche(Article $a): array
    {
        return [...(new ArticleResource($a->refresh()->load(['famille', 'unite', 'codes', 'fournisseur'])))->complet()->resolve(),
            'conditionnements' => Conditionnements::lister($a->id)];
    }
}
