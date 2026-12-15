<?php

use App\Modules\Rapports\Http\Controllers\DetailRapportController;
use App\Modules\Rapports\Http\Controllers\RapportsController;
use Illuminate\Support\Facades\Route;

/*
| Reporting du stock (chargé sous /v1) : synthèse nationale et rapports de consommation.
| Lecture : « Consulter le stock » (sur les sites où on l'a) ; composer les listes : « Gérer les référentiels du catalogue ».
*/
Route::pattern('rapport', '[0-9a-fA-F-]{36}');
Route::pattern('article_rapport', '[0-9a-fA-F-]{36}');

Route::middleware(['connecte', 'permission:stock.consulter'])->prefix('rapports')->group(function () {
    Route::get('/', [RapportsController::class, 'index']);
    Route::get('synthese', [RapportsController::class, 'synthese']);
    Route::get('detail', DetailRapportController::class);          // le détail d'une case (clic dans la synthèse)
    Route::get('{rapport}/consommation', [RapportsController::class, 'consommation']);
});
Route::middleware(['connecte', 'permission:catalogue.referentiels.gerer'])->prefix('rapports')->group(function () {
    Route::post('/', [RapportsController::class, 'store']);
    Route::post('{rapport}/articles', [RapportsController::class, 'ajouter']);
    Route::delete('{rapport}/articles/{article_rapport}', [RapportsController::class, 'retirer']);
});
