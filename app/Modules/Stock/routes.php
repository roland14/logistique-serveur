<?php

use App\Modules\Stock\Http\Controllers\BonsController;
use App\Modules\Stock\Http\Controllers\CloturesController;
use App\Modules\Stock\Http\Controllers\EmplacementsController;
use App\Modules\Stock\Http\Controllers\InventairesController;
use App\Modules\Stock\Http\Controllers\OperationsController;
use App\Modules\Stock\Http\Controllers\StockController;
use App\Modules\Stock\Http\Controllers\TracabiliteController;
use App\Modules\Stock\Http\Controllers\TransfertsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Stock : emplacements, bons (entrées, sorties, ajustements, déplacements, quarantaine),
| transferts entre sites, annulation, consultation et audit
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Le middleware « permission » vérifie que l'utilisateur a le droit sur au moins un site ;
| le site précis de chaque opération est contrôlé dans les services.
*/

// Les identifiants dans les adresses sont toujours des UUID.
Route::pattern('site', '[0-9a-fA-F-]{36}');
Route::pattern('emplacement', '[0-9a-fA-F-]{36}');
Route::pattern('piece', '[0-9a-fA-F-]{36}');
Route::pattern('article', '[0-9a-fA-F-]{36}');
Route::pattern('transfert', '[0-9a-fA-F-]{36}');
Route::pattern('inventaire', '[0-9a-fA-F-]{36}');

Route::middleware('connecte')->prefix('stock')->group(function () {

    // Transporteurs déjà utilisés (agences de fret, compagnies aériennes) : proposés pendant la saisie d'un transport
    Route::get('transferts/transporteurs', [TransfertsController::class, 'transporteurs']);

    // ------------------------------------------------------------ consultation
    Route::middleware('permission:stock.consulter')->group(function () {
        Route::get('etat', [StockController::class, 'etat']);
        Route::get('disponible', [StockController::class, 'disponible']);
        Route::get('articles/{article}/emplacements', [StockController::class, 'emplacements']);
        Route::get('articles/{article}/fiche', [StockController::class, 'fiche']);
        Route::get('bons', [BonsController::class, 'index']);
        Route::get('bons/{piece}', [BonsController::class, 'show']);
        Route::get('transferts', [TransfertsController::class, 'index']);
        Route::get('transferts/{transfert}', [TransfertsController::class, 'show']);
        Route::get('sites/{site}/emplacements', [EmplacementsController::class, 'index']);
        Route::get('series', [TracabiliteController::class, 'series']);
        Route::get('series/trace/{numero}', [TracabiliteController::class, 'trace']);
        Route::get('lots', [TracabiliteController::class, 'lots']);
        Route::get('valorisation', [StockController::class, 'valorisation']);
        Route::get('seuils', [StockController::class, 'seuils']);
    });
    Route::middleware('permission:stock.seuils.gerer')->group(function () {
        Route::put('seuils', [StockController::class, 'definirSeuils']);
        Route::delete('seuils', [StockController::class, 'supprimerSeuils']);
    });

    // ------------------------------------------------------------ saisie
    Route::post('entrees', [BonsController::class, 'entree'])->middleware('permission:stock.entree.saisir');
    Route::post('sorties', [BonsController::class, 'sortie'])->middleware('permission:stock.sortie.saisir');
    Route::post('ajustements', [OperationsController::class, 'ajustement'])->middleware('permission:stock.ajustement.saisir');
    Route::post('deplacements', [OperationsController::class, 'deplacement']);       // droit selon la nature (service)
    Route::post('bons/{piece}/annuler', [BonsController::class, 'annuler'])->middleware('permission:stock.annuler');
    Route::get('bons/{piece}/retour', [BonsController::class, 'retournable'])->middleware('permission:stock.consulter');
    Route::get('retours/sorties', [BonsController::class, 'sortiesRetournables'])->middleware('permission:stock.entree.saisir');
    Route::get('retours', [BonsController::class, 'derniersRetours'])->middleware('permission:stock.consulter');
    Route::post('bons/{piece}/retour', [BonsController::class, 'retour'])->middleware('permission:stock.entree.saisir');

    // ------------------------------------------------------------ transferts entre sites
    Route::post('transferts', [TransfertsController::class, 'store'])->middleware('permission:stock.transfert.expedier');
    Route::post('transferts/{transfert}/reception', [TransfertsController::class, 'reception'])
        ->middleware('permission:stock.transfert.recevoir');
    Route::post('transferts/{transfert}/annuler', [TransfertsController::class, 'annuler'])->middleware('permission:stock.annuler');

    // ------------------------------------------------------------ emplacements
    Route::middleware('permission:stock.emplacements.gerer')->group(function () {
        Route::post('sites/{site}/emplacements', [EmplacementsController::class, 'store']);
        Route::patch('emplacements/{emplacement}', [EmplacementsController::class, 'update']);
    });

    // ------------------------------------------------------------ inventaires (droits vérifiés par site dans le service :
    // un compteur peut ne pas avoir « stock.consulter »)
    Route::get('inventaires', [InventairesController::class, 'index']);   // qui consulte le stock ou compte (service)
    Route::get('inventaires/{inventaire}', [InventairesController::class, 'show']);
    Route::post('inventaires', [InventairesController::class, 'store'])->middleware('permission:stock.inventaire.gerer');
    Route::post('inventaires/{inventaire}/comptage', [InventairesController::class, 'compter'])
        ->middleware('permission:stock.inventaire.compter');
    Route::post('inventaires/{inventaire}/lignes', [InventairesController::class, 'ajouterLigne'])
        ->middleware('permission:stock.inventaire.compter');
    Route::post('inventaires/{inventaire}/valider', [InventairesController::class, 'valider'])
        ->middleware('permission:stock.inventaire.valider');
    Route::post('inventaires/{inventaire}/annuler', [InventairesController::class, 'annuler'])
        ->middleware('permission:stock.inventaire.gerer');

    // ------------------------------------------------------------ clôtures de période (droit global)
    Route::middleware('permission:stock.cloture')->group(function () {
        Route::get('clotures', [CloturesController::class, 'index']);
        Route::get('clotures/controles', [CloturesController::class, 'controles']);
        Route::post('clotures', [CloturesController::class, 'store']);
    });

    // ------------------------------------------------------------ audit
    Route::get('controle', [StockController::class, 'controle'])->middleware('permission:stock.audit');
});
