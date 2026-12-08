<?php

use App\Modules\Notifications\Http\Controllers\NotificationsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Notifications : ce que chacun doit savoir ou faire
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Pas de permission : chaque utilisateur connecté ne voit et ne marque que ses propres notifications.
*/

Route::middleware('connecte')->prefix('notifications')->group(function () {
    Route::get('/', [NotificationsController::class, 'index']);
    Route::get('compteur', [NotificationsController::class, 'compteur']);
    Route::post('tout-lire', [NotificationsController::class, 'toutLire']);
    Route::post('{notification}/lue', [NotificationsController::class, 'lue'])->whereUuid('notification');
});
