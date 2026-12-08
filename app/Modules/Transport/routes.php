<?php

use App\Modules\Transport\Http\Controllers\ExpeditionsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Transport : expéditions et tournées
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
*/

Route::pattern('expedition', '[0-9a-fA-F-]{36}');

Route::middleware('connecte')->prefix('transport/expeditions')->group(function () {
    Route::middleware('permission:transport.consulter')->group(function () {
        Route::get('/', [ExpeditionsController::class, 'index']);
        Route::get('{expedition}', [ExpeditionsController::class, 'show']);
    });
    Route::middleware('permission:transport.gerer')->group(function () {
        Route::post('/', [ExpeditionsController::class, 'store']);
        Route::post('{expedition}/bons', [ExpeditionsController::class, 'ajouterBons']);
        Route::post('{expedition}/partir', [ExpeditionsController::class, 'partir']);
        Route::post('{expedition}/livrer', [ExpeditionsController::class, 'livrer']);
        Route::post('{expedition}/echec', [ExpeditionsController::class, 'echec']);
        Route::post('{expedition}/replanifier', [ExpeditionsController::class, 'replanifier']);
        Route::post('{expedition}/annuler', [ExpeditionsController::class, 'annuler']);
    });
});
