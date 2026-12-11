<?php

use App\Modules\AchatsArticles\Http\Controllers\ArticlesFournisseursController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Liens article ↔ fournisseur (plusieurs fournisseurs par article, un principal).
|--------------------------------------------------------------------------
*/

Route::pattern('lien', '[0-9a-fA-F-]{36}');
Route::pattern('article_af', '[0-9a-fA-F-]{36}');
Route::pattern('fournisseur_af', '[0-9a-fA-F-]{36}');

Route::middleware(['connecte', \App\Commun\Http\Middleware\MasquerPrix::class])->group(function () {
    Route::get('catalogue/articles/{article_af}/fournisseurs', [ArticlesFournisseursController::class, 'duArticle']);
    Route::post('catalogue/articles/{article_af}/fournisseurs', [ArticlesFournisseursController::class, 'enregistrer']);
    Route::get('achats/fournisseurs/{fournisseur_af}/articles', [ArticlesFournisseursController::class, 'duFournisseur']);
    Route::post('achats/fournisseurs/{fournisseur_af}/articles-nouveaux', [ArticlesFournisseursController::class, 'nouveaux']);
    Route::patch('achats/articles-fournisseurs/{lien}', [ArticlesFournisseursController::class, 'modifier']);
    Route::delete('achats/articles-fournisseurs/{lien}', [ArticlesFournisseursController::class, 'retirer']);
});
