<?php

use App\Modules\Analyses\Http\Controllers\AnalysesController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Analyses (M10) : résultats du programme d'analyse Python, servis site par site
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
*/

Route::middleware(['connecte', 'permission:analyses.consulter'])->prefix('analyses')->group(function () {
    Route::get('etat', [AnalysesController::class, 'etat']);
    Route::get('tableau-de-bord', [AnalysesController::class, 'tableauDeBord']);
    Route::get('classification', [AnalysesController::class, 'classification']);
    Route::get('article', [AnalysesController::class, 'article']);
    Route::get('couverture', [AnalysesController::class, 'couverture']);
    Route::get('seuils-recommandes', [AnalysesController::class, 'seuils']);
    Route::post('seuils-recommandes/appliquer', [AnalysesController::class, 'appliquerSeuils'])->middleware('permission:stock.seuils.gerer');
    Route::get('parc', [AnalysesController::class, 'parc']);
});
