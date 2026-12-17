<?php

use App\Modules\Catalogue\Http\Controllers\ArticlesController;
use App\Modules\Catalogue\Http\Controllers\FamillesController;
use App\Modules\Catalogue\Http\Controllers\UnitesController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Catalogue : unités, familles, articles et codes
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Consultation ouverte à tout utilisateur connecté ; modification selon les permissions.
*/

// Les identifiants dans les adresses sont toujours des UUID.
Route::pattern('unite', '[0-9a-fA-F-]{36}');
Route::pattern('famille', '[0-9a-fA-F-]{36}');
Route::pattern('article', '[0-9a-fA-F-]{36}');
Route::pattern('codeArticle', '[0-9a-fA-F-]{36}');
Route::pattern('conditionnement', '[0-9a-fA-F-]{36}');

Route::middleware('connecte')->prefix('catalogue')->group(function () {
    Route::get('unites', [UnitesController::class, 'index']);
    Route::get('familles', [FamillesController::class, 'index']);
    Route::get('articles', [ArticlesController::class, 'index']);
    Route::get('articles/par-code/{valeur}', [ArticlesController::class, 'parCode']);
    Route::get('articles/{article}', [ArticlesController::class, 'show']);
    Route::get('articles/{article}/conditionnements', [ArticlesController::class, 'conditionnements']);

    Route::middleware('permission:catalogue.referentiels.gerer')->group(function () {
        Route::post('unites', [UnitesController::class, 'store']);
        Route::patch('unites/{unite}', [UnitesController::class, 'update']);
        Route::post('familles', [FamillesController::class, 'store']);
        Route::patch('familles/{famille}', [FamillesController::class, 'update']);
    });

    Route::middleware('permission:catalogue.articles.gerer')->group(function () {
        Route::post('articles', [ArticlesController::class, 'store']);
        Route::post('articles/classer', \App\Modules\Catalogue\Http\Controllers\ClasserArticlesController::class);
        Route::patch('articles/{article}', [ArticlesController::class, 'update']);
        Route::delete('articles/{article}', [ArticlesController::class, 'destroy']);
        Route::post('articles/{article}/codes', [ArticlesController::class, 'ajouterCode']);
        Route::delete('articles/{article}/codes/{codeArticle}', [ArticlesController::class, 'retirerCode']);
        Route::post('articles/{article}/conditionnements', [ArticlesController::class, 'ajouterConditionnement']);
        Route::patch('conditionnements/{conditionnement}', [ArticlesController::class, 'modifierConditionnement']);
    });
});
