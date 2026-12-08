<?php

use App\Modules\Parc\Http\Controllers\ExploitationController;
use App\Modules\Parc\Http\Controllers\FlotteController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Parc auto : véhicules, chauffeurs, documents, missions, carburant, entretiens, alertes
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
| Le site du véhicule est contrôlé dans les services.
*/

foreach (['vehicule', 'chauffeur', 'mission', 'plein', 'entretien'] as $parametre) {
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
});
