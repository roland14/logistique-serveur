<?php

use App\Modules\Imports\Http\Controllers\ImportsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Imports : reprise des données depuis Excel ou CSV
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
*/

Route::pattern('type', 'familles|articles|conditionnements|fournisseurs|vehicules|stock_initial|historique');

Route::middleware('connecte')->prefix('imports')->group(function () {
    Route::get('{type}/modele', [ImportsController::class, 'modele']);
    Route::post('{type}', [ImportsController::class, 'importer']);
    Route::post('{type}/lignes', [ImportsController::class, 'importerLignes']);
});
