<?php

use App\Modules\Referentiels\Http\Controllers\ReferentielsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Référentiels gérés à l'écran : localités, types de site, emplois ; codes et références automatiques.
|--------------------------------------------------------------------------
*/

Route::pattern('localite', '[0-9a-fA-F-]{36}');
Route::pattern('emploi', '[0-9a-fA-F-]{36}');
Route::pattern('code_type', '[A-Za-z0-9_-]{1,20}');

Route::middleware('connecte')->group(function () {
    Route::get('localites', [ReferentielsController::class, 'localites']);
    Route::get('types-site', [ReferentielsController::class, 'typesSite']);
    Route::get('stock/emplois', [ReferentielsController::class, 'emplois']);
    Route::get('codes/proposition', [ReferentielsController::class, 'proposerCode']);

    Route::middleware('permission:referentiels.sites.gerer')->group(function () {
        Route::post('localites', [ReferentielsController::class, 'creerLocalite']);
        Route::patch('localites/{localite}', [ReferentielsController::class, 'modifierLocalite']);
        Route::post('types-site', [ReferentielsController::class, 'creerTypeSite']);
        Route::patch('types-site/{code_type}', [ReferentielsController::class, 'modifierTypeSite']);
    });
    Route::middleware('permission:catalogue.referentiels.gerer')->group(function () {
        Route::post('stock/emplois', [ReferentielsController::class, 'creerEmploi']);
        Route::patch('stock/emplois/{emploi}', [ReferentielsController::class, 'modifierEmploi']);
    });
    Route::get('catalogue/articles/prochaine-reference', [ReferentielsController::class, 'prochaineReference'])
        ->middleware('permission:catalogue.articles.gerer');
});
