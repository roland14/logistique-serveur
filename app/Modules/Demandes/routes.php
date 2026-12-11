<?php

use App\Modules\Demandes\Http\Controllers\DemandesController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Demandes : demandes de matériel des directions au magasin
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Le site précis de chaque demande est contrôlé dans le service.
*/

Route::pattern('demande', '[0-9a-fA-F-]{36}');

Route::middleware('connecte')->prefix('demandes')->group(function () {
    // Consultation : tout le site avec « demandes.consulter » ; sinon ses propres demandes (« demandes.saisir »).
    Route::get('/', [DemandesController::class, 'index']);
    Route::get('{demande}', [DemandesController::class, 'show']);
    Route::post('/', [DemandesController::class, 'store'])->middleware('permission:demandes.saisir');
    Route::post('{demande}/approuver', [DemandesController::class, 'approuver'])->middleware('permission:demandes.approuver');
    Route::post('{demande}/rejeter', [DemandesController::class, 'rejeter'])->middleware('permission:demandes.approuver');
    Route::post('{demande}/servir', [DemandesController::class, 'servir'])->middleware('permission:stock.sortie.saisir');
    Route::post('{demande}/cloturer', [DemandesController::class, 'cloturer'])->middleware('permission:demandes.gerer');
    Route::post('{demande}/annuler', [DemandesController::class, 'annuler']);      // l'auteur ou « demandes.gerer » (service)
});
