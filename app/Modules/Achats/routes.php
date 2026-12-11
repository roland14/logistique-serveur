<?php

use App\Modules\Achats\Http\Controllers\CommandesController;
use App\Modules\Achats\Http\Controllers\ConsultationsController;
use App\Modules\Achats\Http\Controllers\DemandesAchatController;
use App\Modules\Achats\Http\Controllers\PerformancesController;
use App\Modules\Achats\Http\Controllers\RetoursController;
use App\Modules\Achats\Http\Controllers\FournisseursController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Achats : fournisseurs, bons de commande, réceptions
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Le site précis de chaque bon de commande est contrôlé dans le service.
*/

Route::pattern('fournisseur', '[0-9a-fA-F-]{36}');
Route::pattern('commande', '[0-9a-fA-F-]{36}');
Route::pattern('consultation', '[0-9a-fA-F-]{36}');
Route::pattern('retour', '[0-9a-fA-F-]{36}');
Route::pattern('demande', '[0-9a-fA-F-]{36}');

Route::middleware(['connecte', \App\Commun\Http\Middleware\MasquerPrix::class])->prefix('achats')->group(function () {

    // ------------------------------------------------------------ fournisseurs (consultation ouverte aux utilisateurs connectés)
    Route::get('fournisseurs', [FournisseursController::class, 'index']);
    Route::get('fournisseurs/{fournisseur}', [FournisseursController::class, 'show']);
    Route::middleware('permission:achats.fournisseurs.gerer')->group(function () {
        Route::post('fournisseurs', [FournisseursController::class, 'store']);
        Route::patch('fournisseurs/{fournisseur}', [FournisseursController::class, 'update']);
    });

    // ------------------------------------------------------------ bons de commande
    Route::middleware('permission:achats.consulter')->group(function () {
        Route::get('commandes', [CommandesController::class, 'index']);
        Route::get('commandes/{commande}', [CommandesController::class, 'show']);
    });
    Route::middleware('permission:achats.commandes.saisir')->group(function () {
        Route::get('suggestions', [CommandesController::class, 'suggestions']);
        Route::post('commandes', [CommandesController::class, 'store']);
        Route::patch('commandes/{commande}', [CommandesController::class, 'update']);
    });
    Route::post('commandes/{commande}/valider', [CommandesController::class, 'valider'])->middleware('permission:achats.commandes.valider');
    Route::post('commandes/{commande}/reception', [CommandesController::class, 'receptionner'])->middleware('permission:stock.entree.saisir');
    Route::post('commandes/{commande}/cloturer', [CommandesController::class, 'cloturer'])->middleware('permission:achats.commandes.gerer');
    Route::post('commandes/{commande}/annuler', [CommandesController::class, 'annuler']);   // le rédacteur ou « gérer » (service)

    // ------------------------------------------------------------ notation des fournisseurs
    Route::middleware('permission:achats.consulter')->group(function () {
        Route::get('fournisseurs-classement', [PerformancesController::class, 'classement']);
        Route::get('fournisseurs/{fournisseur}/performance', [PerformancesController::class, 'show']);
    });
    Route::post('fournisseurs/{fournisseur}/evaluations', [PerformancesController::class, 'evaluer'])
        ->middleware('permission:achats.fournisseurs.evaluer');

    // ------------------------------------------------------------ demandes d'achat (l'auteur voit toujours les siennes : service)
    Route::get('demandes-achat', [DemandesAchatController::class, 'index']);
    Route::get('demandes-achat/{demande}', [DemandesAchatController::class, 'show']);
    Route::post('demandes-achat', [DemandesAchatController::class, 'store'])->middleware('permission:achats.da.saisir');
    Route::patch('demandes-achat/{demande}', [DemandesAchatController::class, 'update']);   // l'auteur ou un approbateur (service)
    Route::middleware('permission:achats.da.approuver')->group(function () {
        Route::post('demandes-achat/{demande}/approuver', [DemandesAchatController::class, 'approuver']);
        Route::post('demandes-achat/{demande}/rejeter', [DemandesAchatController::class, 'rejeter']);
    });
    Route::post('demandes-achat/{demande}/annuler', [DemandesAchatController::class, 'annuler']);   // l'auteur ou un approbateur
    Route::post('demandes-achat/{demande}/commander', [DemandesAchatController::class, 'commander'])
        ->middleware('permission:achats.commandes.saisir');

    // ------------------------------------------------------------ consultations de fournisseurs (devis)
    Route::middleware('permission:achats.consulter')->group(function () {
        Route::get('consultations', [ConsultationsController::class, 'index']);
        Route::get('consultations/{consultation}', [ConsultationsController::class, 'show']);
        Route::get('consultations/{consultation}/comparaison', [ConsultationsController::class, 'comparaison']);
    });
    Route::middleware('permission:achats.consultations.gerer')->group(function () {
        Route::post('consultations', [ConsultationsController::class, 'store']);
        Route::post('consultations/{consultation}/devis', [ConsultationsController::class, 'devis']);
        Route::post('consultations/{consultation}/annuler', [ConsultationsController::class, 'annuler']);
        Route::post('consultations/{consultation}/attribuer', [ConsultationsController::class, 'attribuer'])
            ->middleware('permission:achats.commandes.saisir');
    });

    // ------------------------------------------------------------ retours fournisseur
    Route::middleware('permission:achats.consulter')->group(function () {
        Route::get('retours', [RetoursController::class, 'index']);
        Route::get('retours/{retour}', [RetoursController::class, 'show']);
    });
    Route::middleware('permission:achats.retours.saisir')->group(function () {
        Route::post('retours', [RetoursController::class, 'store'])->middleware('permission:stock.sortie.saisir');
        Route::post('retours/{retour}/regler', [RetoursController::class, 'regler']);
        Route::post('retours/{retour}/recevoir', [RetoursController::class, 'recevoir'])->middleware('permission:stock.entree.saisir');
    });
});
