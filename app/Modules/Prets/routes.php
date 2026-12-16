<?php

use App\Modules\Prets\Http\Controllers\PretsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Prêts : matériel prêté ou affecté aux agents, et son retour au magasin
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
*/

Route::pattern('pret', '[0-9a-fA-F-]{36}');
Route::pattern('demandeur', '[0-9a-fA-F-]{36}');
Route::pattern('reservation', '[0-9a-fA-F-]{36}');

Route::middleware('connecte')->prefix('prets')->group(function () {
    // Disponibilité d'un outil (fiche article) : droit du stock ou des prêts, contrôlé par le service
    Route::get('outils/{article_outil}', [PretsController::class, 'outil'])->where('article_outil', '[0-9a-fA-F-]{36}');

    Route::middleware('permission:prets.consulter')->group(function () {
        Route::get('reservations', [PretsController::class, 'reservations']);
        Route::get('reservations/{reservation}', [PretsController::class, 'reservation']);
        Route::get('', [PretsController::class, 'index']);
        Route::get('{pret}', [PretsController::class, 'show']);
        Route::get('{pret}/fiche', [PretsController::class, 'fiche']);
        Route::get('agents/{demandeur}', [PretsController::class, 'agent']);
    });
    Route::middleware('permission:prets.gerer')->group(function () {
        Route::post('', [PretsController::class, 'store']);
        Route::post('{pret}/retours', [PretsController::class, 'rendre']);
        Route::post('{pret}/prolonger', [PretsController::class, 'prolonger']);
        Route::post('{pret}/annuler', [PretsController::class, 'annuler']);
        Route::post('reservations', [PretsController::class, 'reserver']);
        Route::post('reservations/{reservation}/annuler', [PretsController::class, 'annulerReservation']);
    });
});
