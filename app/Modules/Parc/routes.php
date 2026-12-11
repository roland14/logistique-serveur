<?php

use App\Modules\Parc\Http\Controllers\ExploitationController;
use App\Modules\Parc\Http\Controllers\FlotteController;
use App\Modules\Parc\Http\Controllers\ParcCompletController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Parc auto : véhicules, chauffeurs, documents, missions, carburant, entretiens, alertes
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Le site du véhicule est contrôlé dans les services.
*/

foreach (['vehicule', 'chauffeur', 'mission', 'plein', 'entretien', 'carte', 'sinistre', 'pneu', 'reservation'] as $parametre) {
    Route::pattern($parametre, '[0-9a-fA-F-]{36}');
}

Route::middleware('connecte')->prefix('parc')->group(function () {
    Route::middleware('permission:parc.consulter')->group(function () {
        Route::get('vehicules', [FlotteController::class, 'vehicules']);
        Route::get('vehicules/{vehicule}', [FlotteController::class, 'vehicule']);
        Route::get('chauffeurs', [FlotteController::class, 'chauffeurs']);
        Route::get('missions', [ExploitationController::class, 'missions']);
        Route::get('missions/{mission}', [ExploitationController::class, 'mission']);
        Route::get('pleins', [ExploitationController::class, 'pleins']);
        Route::get('entretiens', [ExploitationController::class, 'entretiens']);
        Route::get('alertes', [FlotteController::class, 'alertes']);
    });

    Route::middleware('permission:parc.vehicules.gerer')->group(function () {
        Route::post('vehicules', [FlotteController::class, 'creerVehicule']);
        Route::patch('vehicules/{vehicule}', [FlotteController::class, 'modifierVehicule']);
        Route::post('vehicules/{vehicule}/documents', [FlotteController::class, 'ajouterDocument']);
        Route::post('chauffeurs', [FlotteController::class, 'creerChauffeur']);
        Route::patch('chauffeurs/{chauffeur}', [FlotteController::class, 'modifierChauffeur']);
    });

    Route::middleware('permission:parc.missions.saisir')->group(function () {
        Route::post('missions', [ExploitationController::class, 'ouvrirMission']);
        Route::post('missions/{mission}/cloturer', [ExploitationController::class, 'cloturerMission']);
        Route::post('missions/{mission}/annuler', [ExploitationController::class, 'annulerMission']);
        Route::post('pleins', [ExploitationController::class, 'saisirPlein']);
        Route::post('pleins/{plein}/annuler', [ExploitationController::class, 'annulerPlein']);
    });

    Route::middleware('permission:parc.entretiens.gerer')->group(function () {
        Route::post('entretiens', [ExploitationController::class, 'ouvrirEntretien']);
        Route::post('entretiens/{entretien}/terminer', [ExploitationController::class, 'terminerEntretien']);
    });

    // ------------------------------------------------------------ cartes carburant
    Route::middleware('permission:parc.consulter')->group(function () {
        Route::get('cartes', [ParcCompletController::class, 'cartes']);
        Route::get('cartes/{carte}/rapprochement', [ParcCompletController::class, 'rapprochement']);
        Route::get('sinistres', [ParcCompletController::class, 'sinistres']);
        Route::get('sinistres/{sinistre}', [ParcCompletController::class, 'sinistre']);
        Route::get('pneus', [ParcCompletController::class, 'pneus']);
        Route::get('vehicules/{vehicule}/pneus', [ParcCompletController::class, 'pneusDuVehicule']);
    });
    Route::middleware('permission:parc.cartes.gerer')->group(function () {
        Route::post('cartes', [ParcCompletController::class, 'creerCarte']);
        Route::patch('cartes/{carte}', [ParcCompletController::class, 'modifierCarte']);
        Route::post('cartes/{carte}/releve', [ParcCompletController::class, 'releve']);
    });

    // ------------------------------------------------------------ sinistres
    Route::middleware('permission:parc.sinistres.gerer')->group(function () {
        Route::post('sinistres', [ParcCompletController::class, 'declarerSinistre']);
        Route::patch('sinistres/{sinistre}', [ParcCompletController::class, 'suivreSinistre']);
        Route::post('sinistres/{sinistre}/clore', [ParcCompletController::class, 'cloreSinistre']);
    });

    // ------------------------------------------------------------ pneus
    Route::middleware('permission:parc.pneus.gerer')->group(function () {
        Route::post('pneus', [ParcCompletController::class, 'creerPneu']);
        Route::post('pneus/{pneu}/monter', [ParcCompletController::class, 'monterPneu']);
        Route::post('pneus/{pneu}/demonter', [ParcCompletController::class, 'demonterPneu']);
        Route::post('pneus/{pneu}/reformer', [ParcCompletController::class, 'reformerPneu']);
    });

    // ------------------------------------------------------------ réservations des véhicules de pool
    // Chacun voit ses demandes ; le parc voit celles de ses sites (service).
    Route::get('reservations', [ParcCompletController::class, 'reservations']);
    Route::post('reservations/{reservation}/annuler', [ParcCompletController::class, 'annulerReservation']);    // demandeur ou gestionnaire
    Route::middleware('permission:parc.reservations.demander')->group(function () {
        Route::get('vehicules-disponibles', [ParcCompletController::class, 'disponibles']);
        Route::post('reservations', [ParcCompletController::class, 'demanderReservation']);
    });
    Route::middleware('permission:parc.reservations.gerer')->group(function () {
        Route::post('reservations/{reservation}/confirmer', [ParcCompletController::class, 'confirmerReservation']);
        Route::post('reservations/{reservation}/refuser', [ParcCompletController::class, 'refuserReservation']);
    });
    Route::post('reservations/{reservation}/demarrer', [ParcCompletController::class, 'demarrerReservation'])
        ->middleware('permission:parc.missions.saisir');
});
