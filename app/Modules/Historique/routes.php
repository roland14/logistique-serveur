<?php

use App\Modules\Historique\Http\Controllers\HistoriqueController;
use Illuminate\Support\Facades\Route;

/*
| Historique repris du fichier Excel (chargé sous /v1), en lecture seule :
|  - résumé par site (lignes, période, date d'import) ;
|  - lignes d'un article, paginées.
| L'import se fait par Paramétrage → Imports (type « historique »).
*/
Route::middleware('connecte')->prefix('historique-excel')->group(function () {
    Route::get('resume', [HistoriqueController::class, 'resume'])->middleware('permission:stock.consulter');
    Route::get('articles/{article}', [HistoriqueController::class, 'article'])->middleware('permission:stock.consulter')->whereUuid('article');
});
