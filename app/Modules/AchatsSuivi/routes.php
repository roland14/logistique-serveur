<?php

use App\Modules\AchatsSuivi\Http\Controllers\SuiviAchatsController;
use Illuminate\Support\Facades\Route;

/*
| Lien magasin ↔ achats (chargé sous /v1) :
|  - ce qui est en commande et demandé pour des articles (sans les prix) ;
|  - la proposition de demande d'achat d'après les seuils.
*/
Route::middleware(['connecte', \App\Commun\Http\Middleware\MasquerPrix::class])->group(function () {
    Route::get('achats/en-commande', [SuiviAchatsController::class, 'enCommande'])->middleware('permission:stock.consulter');
    Route::get('achats/proposition-demande', [SuiviAchatsController::class, 'proposition'])->middleware('permission:achats.da.saisir');
});
