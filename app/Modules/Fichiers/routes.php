<?php

use App\Modules\Fichiers\Http\Controllers\FichiersController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Fichiers : pièces jointes
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Les droits suivent ceux de l'objet auquel le fichier est joint (vérifiés dans le service).
*/

Route::pattern('fichier', '[0-9a-fA-F-]{36}');

Route::middleware('connecte')->prefix('fichiers')->group(function () {
    Route::get('/', [FichiersController::class, 'index']);
    Route::post('/', [FichiersController::class, 'store']);
    Route::get('{fichier}/contenu', [FichiersController::class, 'contenu']);
    Route::post('{fichier}/retirer', [FichiersController::class, 'retirer']);
});
