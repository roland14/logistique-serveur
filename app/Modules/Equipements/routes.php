<?php

use App\Modules\Equipements\Http\Controllers\EquipementsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Équipements installés : lieux, poses, déposes, remplacements
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
*/

Route::pattern('lieu', '[0-9a-fA-F-]{36}');
Route::pattern('pose', '[0-9a-fA-F-]{36}');

Route::middleware('connecte')->prefix('equipements')->group(function () {
    Route::middleware('permission:equipements.consulter')->group(function () {
        Route::get('lieux', [EquipementsController::class, 'lieux']);
        Route::get('lieux/{lieu}', [EquipementsController::class, 'lieu']);
        Route::get('poses', [EquipementsController::class, 'poses']);
        Route::get('parcours', [EquipementsController::class, 'parcours']);
    });
    Route::middleware('permission:equipements.lieux.gerer')->group(function () {
        Route::post('lieux', [EquipementsController::class, 'creerLieu']);
        Route::patch('lieux/{lieu}', [EquipementsController::class, 'modifierLieu']);
    });
    Route::middleware('permission:equipements.gerer')->group(function () {
        Route::post('poses', [EquipementsController::class, 'poser']);
        Route::post('poses/{pose}/deposer', [EquipementsController::class, 'deposer']);
        Route::post('poses/{pose}/remplacer', [EquipementsController::class, 'remplacer']);
    });
});
