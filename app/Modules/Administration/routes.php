<?php

use App\Modules\Administration\Http\Controllers\SuppressionsController;
use Illuminate\Support\Facades\Route;

/*
| Suppressions définitives par l'administrateur (chargé sous /v1), droit « admin.donnees.supprimer » :
|  - GET  …/suppression : ce qui sera supprimé, ou ce qui bloque (rien ne change) ;
|  - POST …/supprimer (motif) : la suppression, recopiée au journal d'audit.
*/
Route::middleware(['connecte', 'permission:admin.donnees.supprimer'])->prefix('admin')->group(function () {
    Route::get('bons/{piece}/suppression', [SuppressionsController::class, 'apercuBon'])->whereUuid('piece');
    Route::post('bons/{piece}/supprimer', [SuppressionsController::class, 'supprimerBon'])->whereUuid('piece');
    Route::get('articles/{article}/suppression', [SuppressionsController::class, 'apercuArticle'])->whereUuid('article');
    Route::post('articles/{article}/supprimer', [SuppressionsController::class, 'supprimerArticle'])->whereUuid('article');
});
