<?php

use App\Modules\Documents\Http\Controllers\DocumentsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Documents : documents PDF et étiquettes à code-barres
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Chaque document reprend les droits de l'objet imprimé : le site précis est contrôlé dans les services.
| Réponse : le PDF (Content-Type application/pdf) ; ?telecharger=1 pour l'enregistrer au lieu de l'ouvrir.
*/

Route::middleware('connecte')->prefix('documents')->group(function () {
    Route::get('bons/{piece}', [DocumentsController::class, 'bon'])->whereUuid('piece')->middleware('permission:stock.consulter');
    Route::get('commandes/{commande}', [DocumentsController::class, 'commande'])->whereUuid('commande')
        ->middleware('permission:achats.consulter');
    Route::get('expeditions/{expedition}', [DocumentsController::class, 'expedition'])->whereUuid('expedition')
        ->middleware('permission:transport.consulter');
    // Le compteur peut ne pas avoir « stock.consulter » : droits vérifiés par site dans le service
    Route::get('inventaires/{inventaire}', [DocumentsController::class, 'inventaire'])->whereUuid('inventaire');
    Route::middleware('permission:achats.consulter')->group(function () {
        Route::get('retours/{retour}', [DocumentsController::class, 'retour'])->whereUuid('retour');
        Route::get('consultations/{consultation}', [DocumentsController::class, 'consultation'])->whereUuid('consultation');
    });
    Route::get('demandes/{demande}', [DocumentsController::class, 'demande'])->whereUuid('demande')
        ->middleware('permission:demandes.consulter');

    Route::middleware('permission:stock.consulter')->prefix('etiquettes')->group(function () {
        Route::get('articles', [DocumentsController::class, 'etiquettesArticles']);
        Route::get('emplacements', [DocumentsController::class, 'etiquettesEmplacements']);
        Route::get('conditionnements', [DocumentsController::class, 'etiquettesConditionnements']);
        Route::get('bons/{piece}', [DocumentsController::class, 'etiquettesBon'])->whereUuid('piece');
    });
});
