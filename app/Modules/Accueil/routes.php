<?php

use App\Modules\Accueil\Http\Controllers\AccueilController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Accueil : écran « Ma journée » et recherche universelle de l'application web
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Pas de permission propre : chaque carte et chaque résultat dépend des droits de la personne.
*/

Route::middleware('connecte')->group(function () {
    Route::get('accueil', [AccueilController::class, 'accueil']);       // ?site_id=
    Route::get('recherche', [AccueilController::class, 'recherche']);   // ?q=&site_id=
    // Tous les sites actifs (même hors périmètre) : destinations possibles d'un transfert
    Route::get('stock/destinations', [AccueilController::class, 'destinations'])->middleware('permission:stock.transfert.expedier');
});
